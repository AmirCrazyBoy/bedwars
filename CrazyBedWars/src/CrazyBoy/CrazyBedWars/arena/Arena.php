<?php

declare(strict_types=1);

namespace CrazyBoy\CrazyBedWars\arena;

use CrazyBoy\CrazyBedWars\CrazyBedWars;
use CrazyBoy\CrazyBedWars\entity\TeamMinion;
use pocketmine\block\Block;
use pocketmine\block\Bed;
use pocketmine\block\utils\DyeColor;
use pocketmine\block\VanillaBlocks;
use pocketmine\entity\effect\EffectInstance;
use pocketmine\entity\effect\VanillaEffects;
use pocketmine\entity\Location;
use pocketmine\item\Armor;
use pocketmine\item\enchantment\EnchantmentInstance;
use pocketmine\item\enchantment\VanillaEnchantments;
use pocketmine\item\Sword;
use pocketmine\item\VanillaItems;
use pocketmine\math\Vector3;
use pocketmine\player\GameMode;
use pocketmine\player\Player;
use pocketmine\world\Position;
use pocketmine\world\World;

class Arena {

	public const STATE_WAITING = "waiting";
	public const STATE_STARTING = "starting";
	public const STATE_IN_GAME = "ingame";
	public const STATE_RESTARTING = "restarting";

	private const TICKS_PER_SECOND = 20;
	private const RESET_WAIT_LIMIT = 20 * 30;
	private const COUNTDOWN_BROADCASTS = [30, 20, 10, 5, 4, 3, 2, 1];
	private const FULL_COUNTDOWN = 5;
	private const SPAWN_OFFSETS = [[-0.6, -0.6], [0.6, -0.6], [-0.6, 0.6], [0.6, 0.6]];
	private const LOBBY_OFFSETS = [[0.0, 0.0], [0.7, 0.0], [-0.7, 0.0], [0.0, 0.7], [0.0, -0.7], [0.7, 0.7], [-0.7, -0.7]];

	private CrazyBedWars $plugin;
	private string $name;
	private ArenaMode $mode;
	private World $world;

	private ?Location $waitingLobby = null;

	private array $teams = [];
	private array $generators = [];

	private array $players = [];
	/** @var array<string, Player> eliminated players still watching the match */
	private array $spectators = [];
	/** @var array<string, ?Team> eliminated players waiting for their respawn to start spectating */
	private array $pendingSpectators = [];
	private array $matchStats = [];
	private array $placedBlocks = [];
	private array $hiddenBeds = [];
	private array $restore = [];

	private bool $dirty = false;
	private bool $resetPending = false;
	private int $resetWaitTicks = 0;
	private int $tickCounter = 0;
	private string $state = self::STATE_WAITING;
	private int $countdown = 0;
	private int $elapsed = 0;

	public function __construct(CrazyBedWars $plugin, string $name, ArenaMode $mode, World $world) {
		$this->plugin = $plugin;
		$this->name = $name;
		$this->mode = $mode;
		$this->world = $world;

		foreach ($mode->getTeamKeys() as $key) {
			$this->teams[$key] = new Team($key, $mode->getTeamSize());
		}
	}

	public static function fromArray(CrazyBedWars $plugin, string $name, array $data, World $world): ?self {
		$mode = ArenaMode::fromName((string) ($data["mode"] ?? ""));
		if ($mode === null) {
			return null;
		}

		$arena = new self($plugin, $name, $mode, $world);

		$lobby = $data["waiting-lobby"] ?? null;
		if (is_array($lobby)) {
			$arena->setWaitingLobby($arena->locationFrom($lobby));
		}

		foreach ((array) ($data["teams"] ?? []) as $key => $teamData) {
			$team = $arena->getTeam((string) $key);
			if ($team === null || !is_array($teamData)) {
				continue;
			}

			$spawn = $teamData["spawn"] ?? null;
			if (is_array($spawn)) {
				$team->setSpawn($arena->locationFrom($spawn));
			}

			$bed = $teamData["bed"] ?? null;
			if (is_array($bed)) {
				$team->setBed($arena->positionFrom($bed));
			}

			$shop = $teamData["shop"] ?? null;
			if (is_array($shop)) {
				$team->setShop($arena->locationFrom($shop));
			}

			$upgradeShop = $teamData["upgrade-shop"] ?? null;
			if (is_array($upgradeShop)) {
				$team->setUpgradeShop($arena->locationFrom($upgradeShop));
			}
		}

		foreach ((array) ($data["generators"] ?? []) as $generatorData) {
			if (!is_array($generatorData)) {
				continue;
			}

			$generator = Generator::fromArray($generatorData, $world);
			if ($generator === null) {
				continue;
			}

			$teamKey = $generatorData["team"] ?? null;
			if (is_string($teamKey)) {
				$generator->setTeam($arena->getTeam($teamKey));
			}

			$arena->addGenerator($generator);
		}

		return $arena;
	}

	public function toArray(): array {
		$teams = [];
		foreach ($this->teams as $key => $team) {
			$spawn = $team->getSpawn();
			$bed = $team->getBed();
			$shop = $team->getShop();
			$upgradeShop = $team->getUpgradeShop();

			$teams[$key] = [
				"spawn" => $spawn === null ? null : $this->locationToArray($spawn),
				"bed" => $bed === null ? null : [
					"x" => $bed->getFloorX(),
					"y" => $bed->getFloorY(),
					"z" => $bed->getFloorZ(),
				],
				"shop" => $shop === null ? null : $this->locationToArray($shop),
				"upgrade-shop" => $upgradeShop === null ? null : $this->locationToArray($upgradeShop),
			];
		}

		$generators = [];
		foreach ($this->generators as $generator) {
			$generators[] = $generator->toArray();
		}

		return [
			"mode" => $this->mode->value,
			"dirty" => $this->dirty,
			"world" => $this->world->getFolderName(),
			"waiting-lobby" => $this->waitingLobby === null ? null : $this->locationToArray($this->waitingLobby),
			"teams" => $teams,
			"generators" => $generators,
		];
	}

	public function getName(): string {
		return $this->name;
	}

	public function getMode(): ArenaMode {
		return $this->mode;
	}

	public function getWorld(): World {
		return $this->world;
	}

	public function setWorld(World $world): void {
		$previous = $this->world;
		$this->world = $world;

		if ($previous === $world) {
			return;
		}

		if ($this->waitingLobby !== null) {
			$this->waitingLobby = Location::fromObject($this->waitingLobby, $world, $this->waitingLobby->getYaw(), $this->waitingLobby->getPitch());
		}

		foreach ($this->teams as $team) {
			$spawn = $team->getSpawn();
			if ($spawn !== null) {
				$team->setSpawn(Location::fromObject($spawn, $world, $spawn->getYaw(), $spawn->getPitch()));
			}

			$bed = $team->getBed();
			if ($bed !== null) {
				$team->setBed(Position::fromObject($bed, $world));
			}

			$shop = $team->getShop();
			if ($shop !== null) {
				$team->setShop(Location::fromObject($shop, $world, $shop->getYaw(), $shop->getPitch()));
			}

			$upgradeShop = $team->getUpgradeShop();
			if ($upgradeShop !== null) {
				$team->setUpgradeShop(Location::fromObject($upgradeShop, $world, $upgradeShop->getYaw(), $upgradeShop->getPitch()));
			}
		}

		foreach ($this->generators as $generator) {
			$generator->setPosition(Position::fromObject($generator->getPosition(), $world));
		}
	}

	public function getState(): string {
		return $this->state;
	}

	public function isDirty(): bool {
		return $this->dirty;
	}

	public function setDirty(bool $dirty): void {
		$this->dirty = $dirty;
	}

	public function getWaitingLobby(): ?Location {
		return $this->waitingLobby;
	}

	public function setWaitingLobby(?Location $waitingLobby): void {
		$this->waitingLobby = $waitingLobby;
	}

	public function getTeams(): array {
		return $this->teams;
	}

	public function getActiveTeams(): array {
		$teams = [];
		foreach ($this->teams as $key => $team) {
			if ($team->isEliminated() || $team->count() === 0) {
				continue;
			}

			$teams[$key] = $team;
		}

		return $teams;
	}

	public function getTeam(string $key): ?Team {
		return $this->teams[$key] ?? null;
	}

	public function getTeamByPlayer(Player $player): ?Team {
		foreach ($this->teams as $team) {
			if ($team->hasPlayer($player)) {
				return $team;
			}
		}

		return null;
	}

	public function getTeamByBed(Position $position): ?Team {
		$x = $position->getFloorX();
		$y = $position->getFloorY();
		$z = $position->getFloorZ();

		foreach ($this->teams as $team) {
			$bed = $team->getBed();
			if ($bed === null || $bed->getFloorY() !== $y) {
				continue;
			}

			if (abs($bed->getFloorX() - $x) + abs($bed->getFloorZ() - $z) <= 1) {
				return $team;
			}
		}

		return null;
	}

	public function getGenerators(): array {
		return $this->generators;
	}

	public function addGenerator(Generator $generator): void {
		$this->generators[] = $generator;
	}

	public function clearGenerators(): void {
		foreach ($this->generators as $generator) {
			$generator->reset();
		}

		$this->generators = [];
	}

	public function getPlayers(): array {
		return array_values($this->players);
	}

	public function getPlayerCount(): int {
		return count($this->players);
	}

	public function hasPlayer(Player $player): bool {
		return isset($this->players[$player->getUniqueId()->toString()]);
	}

	public function getMaxPlayers(): int {
		return $this->mode->getMaxPlayers();
	}

	public function getVoidY(): int {
		$lowest = null;
		foreach ($this->teams as $team) {
			$spawn = $team->getSpawn();
			if ($spawn !== null && ($lowest === null || $spawn->getY() < $lowest)) {
				$lowest = $spawn->getY();
			}
		}

		$configured = $this->plugin->getVoidY();

		return $lowest === null ? $configured : min($configured, (int) $lowest - 25);
	}

	public function getMinPlayers(): int {
		$override = (int) $this->plugin->getConfig()->get("min-players", 0);

		return $override > 0 ? min($override, $this->mode->getMaxPlayers()) : $this->mode->getMinPlayers();
	}

	public function getCountdown(): int {
		return $this->countdown;
	}

	public function getElapsed(): int {
		return $this->elapsed;
	}

	public function isReady(): bool {
		if ($this->waitingLobby === null || $this->generators === []) {
			return false;
		}

		foreach ($this->teams as $team) {
			if (!$team->isConfigured()) {
				return false;
			}
		}

		return true;
	}

	public function findTeamFor(int $size): ?Team {
		$best = null;
		foreach ($this->teams as $team) {
			if ($team->isEliminated() || $team->getFreeSlots() < $size) {
				continue;
			}
			if ($best === null || $team->count() < $best->count()) {
				$best = $team;
			}
		}

		return $best;
	}

	public function addPlayer(Player $player, ?Team $team = null): bool {
		return $this->addPlayers([$player], $team);
	}

	public function addPlayers(array $players, ?Team $team = null): bool {
		$count = count($players);
		if ($count === 0 || $this->getPlayerCount() + $count > $this->getMaxPlayers()) {
			return false;
		}

		$team ??= $this->findTeamFor($count);
		if ($team === null || $team->getFreeSlots() < $count) {
			return false;
		}

		foreach ($players as $player) {
			if (!$player instanceof Player || !$player->isOnline() || $this->hasPlayer($player)) {
				return false;
			}
		}

		$lang = $this->plugin->getLang();
		foreach ($players as $player) {
			$team->addPlayer($player);
			$this->players[$player->getUniqueId()->toString()] = $player;
			$this->initStats($player);
			$this->snapshotPlayer($player);
			$this->prepareForLobby($player);
			$player->sendMessage($lang->message("general.team-joined", ["team" => $team->getDisplayName()]));
			$this->broadcast($lang->message("general.join-broadcast", [
				"player" => $player->getName(),
				"current" => $this->getPlayerCount(),
				"max" => $this->getMaxPlayers(),
			]));
			$this->plugin->getScoreHud()->update($player, true);
		}

		return true;
	}

	public function removePlayer(Player $player): void {
		$uuid = $player->getUniqueId()->toString();
		if (!isset($this->players[$uuid])) {
			return;
		}

		$team = $this->getTeamByPlayer($player);
		if ($team !== null) {
			$team->removePlayer($player);
		}

		unset($this->players[$uuid], $this->matchStats[$uuid]);

		$this->broadcast($this->plugin->getLang()->message("general.quit-broadcast", [
			"player" => $player->getName(),
			"current" => $this->getPlayerCount(),
			"max" => $this->getMaxPlayers(),
		]));

		$this->restorePlayer($player, $player->isOnline());

		$this->plugin->getScoreHud()->update($player, true);
		$this->checkWin();

		if ($this->getPlayerCount() === 0 && $this->state === self::STATE_IN_GAME) {
			$this->reset();
		}
	}

	/**
	 * Eliminates a player from the match but keeps them in the arena as a spectator once they
	 * respawn. Called from the death event, while the player is still on the death screen.
	 */
	public function handleFinalDeath(Player $player): void {
		$uuid = $player->getUniqueId()->toString();
		if (!isset($this->players[$uuid])) {
			return;
		}

		$team = $this->getTeamByPlayer($player);
		if ($team !== null) {
			$team->removePlayer($player);
		}

		unset($this->players[$uuid], $this->matchStats[$uuid]);
		$this->pendingSpectators[$uuid] = ["player" => $player, "team" => $team];

		$this->plugin->getScoreHud()->update($player, true);
		$this->checkWin();

		if ($this->getPlayerCount() === 0 && $this->state === self::STATE_IN_GAME) {
			$this->reset();
		}
	}

	public function isPendingSpectator(Player $player): bool {
		return array_key_exists($player->getUniqueId()->toString(), $this->pendingSpectators);
	}

	public function getPendingSpectatorTeam(Player $player): ?Team {
		return $this->pendingSpectators[$player->getUniqueId()->toString()]["team"] ?? null;
	}

	/**
	 * Turns a pending spectator into a real one: spectator gamemode plus the spectator hotbar.
	 * Must be called from PlayerRespawnEvent, never while the player is still dead.
	 */
	public function startSpectating(Player $player): void {
		$uuid = $player->getUniqueId()->toString();
		if (!array_key_exists($uuid, $this->pendingSpectators)) {
			return;
		}

		$team = $this->pendingSpectators[$uuid]["team"];
		unset($this->pendingSpectators[$uuid]);
		$this->spectators[$uuid] = $player;

		$player->setGamemode(GameMode::SPECTATOR());
		$player->getInventory()->clearAll();
		$player->getArmorInventory()->clearAll();
		$player->getOffHandInventory()->clearAll();
		$player->getEffects()->clear();
		$player->setHealth($player->getMaxHealth());

		$this->giveSpectatorItems($player, $team);
	}

	public function isSpectator(Player $player): bool {
		$uuid = $player->getUniqueId()->toString();

		return isset($this->spectators[$uuid]) || array_key_exists($uuid, $this->pendingSpectators);
	}

	public function getSpectators(): array {
		return array_values($this->spectators);
	}

	public function removeSpectator(Player $player): void {
		$uuid = $player->getUniqueId()->toString();

		if (isset($this->spectators[$uuid])) {
			unset($this->spectators[$uuid]);
		} elseif (array_key_exists($uuid, $this->pendingSpectators)) {
			unset($this->pendingSpectators[$uuid]);
		} else {
			return;
		}

		$this->restorePlayer($player, $player->isOnline());
	}

	/**
	 * Hands the lobby inventory back to everyone who is only watching (or about to).
	 */
	private function releaseSpectators(bool $teleport): void {
		foreach ($this->spectators as $spectator) {
			if ($spectator->isOnline()) {
				$this->restorePlayer($spectator, $teleport);
			}
		}

		foreach ($this->pendingSpectators as $entry) {
			$spectator = $entry["player"];
			if ($spectator->isOnline()) {
				$this->restorePlayer($spectator, $teleport);
			}
		}

		$this->spectators = [];
		$this->pendingSpectators = [];
	}

	private function giveSpectatorItems(Player $player, ?Team $team): void {
		$lang = $this->plugin->getLang();
		$inventory = $player->getInventory();
		$inventory->clearAll();
		$inventory->setHeldItemIndex(0);

		$teleporter = VanillaItems::COMPASS()->setCustomName($lang->get("spectator.teleporter"));
		$tag = $teleporter->getNamedTag();
		$tag->setByte("bw-spectate", 1);
		$inventory->setItem(0, $teleporter->setNamedTag($tag));

		$again = VanillaItems::PAPER()->setCustomName($lang->get("spectator.play-again"));
		$tag = $again->getNamedTag();
		$tag->setByte("bw-play-again", 1);
		$inventory->setItem(7, $again->setNamedTag($tag));

		$leave = VanillaBlocks::BED()->setColor(DyeColor::RED)->asItem()->setCustomName($lang->get("spectator.return"));
		$tag = $leave->getNamedTag();
		$tag->setByte("bw-return", 1);
		$inventory->setItem(8, $leave->setNamedTag($tag));
	}

	public function getKills(Player $player): int {
		return $this->matchStats[$player->getUniqueId()->toString()]["kills"] ?? 0;
	}
	public function getFinalKills(Player $player): int {
		return $this->matchStats[$player->getUniqueId()->toString()]["final_kills"] ?? 0;
	}

	public function getBedsBroken(Player $player): int {
		return $this->matchStats[$player->getUniqueId()->toString()]["beds"] ?? 0;
	}

	public function addKill(Player $player): void {
		$this->initStats($player);
		$this->matchStats[$player->getUniqueId()->toString()]["kills"]++;
	}

	public function addFinalKill(Player $player): void {
		$this->initStats($player);
		$this->matchStats[$player->getUniqueId()->toString()]["final_kills"]++;
	}

	public function addBedBroken(Player $player): void {
		$this->initStats($player);
		$this->matchStats[$player->getUniqueId()->toString()]["beds"]++;
	}

	public function addPlacedBlock(Vector3 $position): void {
		$this->recordBlock(new Vector3($position->getFloorX(), $position->getFloorY(), $position->getFloorZ()), VanillaBlocks::AIR());
	}

	public function recordBlock(Vector3 $position, Block $original): void {
		$hash = World::blockHash($position->getFloorX(), $position->getFloorY(), $position->getFloorZ());
		if (isset($this->placedBlocks[$hash])) {
			return;
		}

		$this->placedBlocks[$hash] = ["position" => $position, "block" => $original];
	}

	public function isPlacedBlock(int $hash): bool {
		return isset($this->placedBlocks[$hash]);
	}

	public function tick(): void {
		if ($this->resetPending) {
			if ($this->hasDeadPlayerInside() && $this->resetWaitTicks < self::RESET_WAIT_LIMIT) {
				$this->resetWaitTicks++;
				return;
			}

			$this->resetPending = false;
			$this->resetWaitTicks = 0;
			$this->reset(true);
			return;
		}

		$this->tickCounter++;
		$second = $this->tickCounter >= self::TICKS_PER_SECOND;

		if ($second) {
			$this->tickCounter = 0;
		}

		switch ($this->state) {
			case self::STATE_WAITING:
				if ($second && $this->getPlayerCount() >= $this->getMinPlayers()) {
					$this->startCountdown();
				}
				return;
			case self::STATE_STARTING:
				if ($second) {
					$this->tickCountdown();
				}
				return;
			case self::STATE_IN_GAME:
				if ($second) {
					$this->elapsed++;
					$this->verifyBeds();
				}

				foreach ($this->generators as $generator) {
					$generator->tick();
				}
				return;
			case self::STATE_RESTARTING:
				if (!$second) {
					return;
				}

				$this->countdown--;
				if ($this->countdown <= 0) {
					$this->reset();
				}
				return;
		}
	}

	public function reset(bool $force = false): void {
		// PocketMine teleports (and therefore breaks) players who are still on the death screen
		// when the arena world is unloaded, so wait for them to finish respawning first.
		if (!$force && $this->hasDeadPlayerInside()) {
			$this->resetPending = true;

			return;
		}

		$this->resetPending = false;
		$this->resetWaitTicks = 0;

		$returning = $this->players;

		foreach ($this->players as $player) {
			if (!isset($this->restore[$player->getUniqueId()->toString()])) {
				continue;
			}

			$this->restorePlayer($player, $player->isOnline());
		}

		foreach ($this->spectators as $spectator) {
			if ($spectator->isOnline()) {
				$this->restorePlayer($spectator, true);
			}
		}

		foreach ($this->pendingSpectators as $entry) {
			if ($entry["player"]->isOnline()) {
				$this->restorePlayer($entry["player"], true);
			}
		}

		$this->players = [];
		$this->spectators = [];
		$this->pendingSpectators = [];
		$this->matchStats = [];
		$this->restore = [];

		foreach ($this->teams as $team) {
			$team->clear();
			$team->setBedAlive(true);
			$team->setEliminated(false);
		}

		foreach ($this->generators as $generator) {
			$generator->reset();
		}

		$this->restorePlacedBlocks();
		$this->restoreHiddenBeds();
		$this->despawnGolems();

		$this->state = self::STATE_WAITING;
		$this->countdown = 0;
		$this->elapsed = 0;
		$this->dirty = false;
		$this->plugin->getArenaManager()->save();

		$resetter = new WorldResetter($this->plugin);
		if (!$resetter->hasBackup($this)) {
			$this->plugin->getLogger()->warning("Arena " . $this->getName() . " has no backup, so the map was not reset. Run /bw savebackup " . $this->getName() . " once the map is clean.");
		} elseif (!$resetter->restore($this)) {
			$this->plugin->getLogger()->warning("Arena " . $this->getName() . ": restoring the world from backup failed.");
		}

		foreach ($returning as $player) {
			if ($player->isOnline() && $player->getWorld() === $this->world) {
				$this->sendToLobbyOrQueue($player);
			}
		}

		$this->plugin->getShopVillager()->spawnArena($this);
		$this->plugin->getScoreHud()->updateAll();
	}

	public function releasePlayers(): void {
		foreach ($this->players as $player) {
			if (!$player->isOnline()) {
				continue;
			}

			$this->restorePlayer($player, true);
		}

		foreach ($this->spectators as $spectator) {
			if ($spectator->isOnline()) {
				$this->restorePlayer($spectator, true);
			}
		}

		foreach ($this->pendingSpectators as $entry) {
			if ($entry["player"]->isOnline()) {
				$this->restorePlayer($entry["player"], true);
			}
		}

		$this->players = [];
		$this->spectators = [];
		$this->pendingSpectators = [];
		$this->matchStats = [];
		$this->restore = [];

		foreach ($this->teams as $team) {
			$team->clear();
			$team->setBedAlive(true);
			$team->setEliminated(false);
		}

		foreach ($this->generators as $generator) {
			$generator->reset();
		}

		$this->restorePlacedBlocks();
		$this->restoreHiddenBeds();
		$this->despawnGolems();

		$this->state = self::STATE_WAITING;
		$this->countdown = 0;
		$this->elapsed = 0;
	}

	public function restoreWorldState(): void {
		$this->restorePlacedBlocks();
		$this->restoreHiddenBeds();
	}

	public function broadcast(string $message): void {
		foreach ($this->players as $player) {
			$player->sendMessage($message);
		}

		foreach ($this->spectators as $player) {
			$player->sendMessage($message);
		}
	}

	private function startCountdown(): void {
		$this->state = self::STATE_STARTING;
		$this->countdown = $this->plugin->getCountdown();
		$this->broadcast($this->plugin->getLang()->message("general.countdown-broadcast", ["time" => $this->countdown]));
	}

	private function tickCountdown(): void {
		$lang = $this->plugin->getLang();

		if ($this->getPlayerCount() < $this->getMinPlayers()) {
			$this->state = self::STATE_WAITING;
			$this->countdown = 0;
			$this->broadcast($lang->message("general.countdown-cancelled"));
			return;
		}

		if ($this->getPlayerCount() >= $this->getMaxPlayers() && $this->countdown > self::FULL_COUNTDOWN) {
			$this->countdown = self::FULL_COUNTDOWN;
			$this->broadcast($lang->message("general.countdown-broadcast", ["time" => $this->countdown]));

			return;
		}

		$this->countdown--;
		if (in_array($this->countdown, self::COUNTDOWN_BROADCASTS, true)) {
			$this->broadcast($lang->message("general.countdown-broadcast", ["time" => $this->countdown]));
		}

		if ($this->countdown <= 0) {
			$this->startGame();
		}
	}

	private function startGame(): void {
		$this->state = self::STATE_IN_GAME;
		$this->countdown = 0;
		$this->elapsed = 0;
		$this->dirty = true;
		$this->plugin->getArenaManager()->save();

		foreach ($this->teams as $team) {
			if ($team->count() === 0) {
				$this->hideBed($team);
				$team->setEliminated(true);
				continue;
			}

			$this->warnIfBedMissing($team);

			$index = 0;
			foreach ($team->getPlayers() as $player) {
				$this->prepareForGame($player, $team, $index);
				$index++;
			}
		}

		foreach ($this->generators as $generator) {
			$generator->reset();
			$generator->updateParticle();
		}

		$this->plugin->getShopVillager()->spawnArena($this);

		$this->broadcast($this->plugin->getLang()->message("general.game-started"));
		$this->plugin->getScoreHud()->updateAll();
	}

	private function endGame(?Team $winner): void {
		$lang = $this->plugin->getLang();
		$stats = $this->plugin->getStats();

		foreach ($this->players as $player) {
			$team = $this->getTeamByPlayer($player);
			$stats->addGamePlayed($player);

			if ($winner !== null && $team === $winner) {
				$stats->addWin($player);
			} else {
				$stats->addLoss($player);
			}

			$this->restorePlayer($player, $player->isOnline());
			$this->plugin->getScoreHud()->update($player, true);
		}

		$this->state = self::STATE_RESTARTING;
		$this->countdown = $this->plugin->getRestartDelay();

		if ($winner !== null) {
			$this->broadcast($lang->message("general.winner", ["team" => $winner->getDisplayName()]));
		}

		$this->broadcast($lang->message("general.game-over"));

		// Spectators are done watching: give their lobby inventory back before the snapshots go.
		$this->releaseSpectators(true);

		$this->players = [];
		$this->restore = [];
	}

	private function checkWin(): void {
		if ($this->state !== self::STATE_IN_GAME) {
			return;
		}

		$alive = [];
		foreach ($this->teams as $team) {
			if (!$team->isEliminated() && $team->count() > 0) {
				$alive[] = $team;
			}
		}

		if (count($alive) <= 1) {
			$this->endGame($alive[0] ?? null);
		}
	}

	private function snapshotPlayer(Player $player): void {
		$uuid = $player->getUniqueId()->toString();
		if (isset($this->restore[$uuid])) {
			return;
		}

		$this->restore[$uuid] = [
			"gamemode" => $player->getGamemode(),
			"inventory" => $player->getInventory()->getContents(),
			"armor" => $player->getArmorInventory()->getContents(),
			"offhand" => $player->getOffHandInventory()->getContents(),
			"ender" => $player->getEnderInventory()->getContents(),
		];
	}

	private function restorePlayer(Player $player, bool $teleport): void {
		$uuid = $player->getUniqueId()->toString();
		$snapshot = $this->restore[$uuid] ?? null;
		unset($this->restore[$uuid]);

		// A player who is still on the death screen must not be moved or healed: PocketMine keeps
		// the network session on DeathPacketHandler until the client finishes its respawn
		// handshake, and touching the player in between leaves the session stuck there (no
		// movement, no commands) until the client reconnects.
		$dead = !$player->isAlive();

		try {
			$player->removeCurrentWindow();
		} catch (\Throwable $e) {
			// a stale window from a previous world instance; the container handler clears it on demand
		}

		$inventory = $player->getInventory();
		$inventory->clearAll();
		$player->getArmorInventory()->clearAll();
		$player->getOffHandInventory()->clearAll();
		$player->getEffects()->clear();
		$inventory->setHeldItemIndex(0);

		$ender = $player->getEnderInventory();
		$ender->clearAll();

		if ($snapshot !== null) {
			$inventory->setContents($snapshot["inventory"]);
			$player->getArmorInventory()->setContents($snapshot["armor"]);
			$player->getOffHandInventory()->setContents($snapshot["offhand"]);
			$ender->setContents($snapshot["ender"] ?? []);
			$player->setGamemode($snapshot["gamemode"]);
		} else {
			$player->setGamemode(GameMode::SURVIVAL());
		}

		if (!$dead) {
			$player->setHealth($player->getMaxHealth());
			$player->getHungerManager()->setFood(20.0);
			$player->getHungerManager()->setSaturation(20.0);
		}

		if ($teleport) {
			$this->sendToLobbyOrQueue($player);
		}
	}

	/**
	 * Sends a living player to the server lobby right away. A dead player is only queued: the
	 * teleport happens in PlayerRespawnEvent, once the client has completed its respawn.
	 */
	private function sendToLobbyOrQueue(Player $player): void {
		if (!$player->isOnline()) {
			return;
		}

		if (!$player->isAlive()) {
			$this->plugin->queueLobbyRespawn($player);

			return;
		}

		$this->sendToServerLobby($player);
	}

	private function hasDeadPlayerInside(): bool {
		if (!$this->world->isLoaded()) {
			return false;
		}

		foreach ($this->world->getPlayers() as $player) {
			if (!$player->isAlive()) {
				return true;
			}
		}

		return false;
	}

	public function sendToServerLobby(Player $player): void {
		$default = $this->plugin->getServer()->getWorldManager()->getDefaultWorld();
		if ($default !== null && $default->isLoaded()) {
			$player->teleport($default->getSafeSpawn());
			return;
		}

		$this->sendToLobby($player);
	}

	public function returnToLobby(Player $player): void {
		$this->sendToLobby($player);
	}

	public function getLobbyVoidY(): ?int {
		if ($this->waitingLobby === null) {
			return null;
		}

		return (int) floor($this->waitingLobby->getY()) - 8;
	}

	private function sendToLobby(Player $player): void {
		$lobby = $this->waitingLobby;
		if ($lobby === null) {
			return;
		}

		$world = $lobby->getWorld();
		if (!$world->isLoaded()) {
			return;
		}

		$world->loadChunk($lobby->getFloorX() >> 4, $lobby->getFloorZ() >> 4);

		$offset = self::LOBBY_OFFSETS[abs(crc32($player->getUniqueId()->toString())) % count(self::LOBBY_OFFSETS)];
		$x = $lobby->getX() + $offset[0];
		$z = $lobby->getZ() + $offset[1];
		$y = $lobby->getY();

		$floorX = (int) floor($x);
		$floorZ = (int) floor($z);
		$world->loadChunk($floorX >> 4, $floorZ >> 4);

		$below = $world->getBlockAt($floorX, (int) floor($y) - 1, $floorZ)->getName();
		$feet = $world->getBlockAt($floorX, (int) floor($y), $floorZ)->getName();
		$head = $world->getBlockAt($floorX, (int) floor($y) + 1, $floorZ)->getName();

		if ($below === "Air" || $feet !== "Air" || $head !== "Air") {
			$player->teleport($lobby, $lobby->getYaw(), $lobby->getPitch());
			return;
		}

		$player->teleport(new Location($x, $y, $z, $world, $lobby->getYaw(), $lobby->getPitch()));
	}

	private function prepareForLobby(Player $player): void {
		$player->setGamemode(GameMode::ADVENTURE());
		$player->getInventory()->clearAll();
		$player->getArmorInventory()->clearAll();
		$player->getOffHandInventory()->clearAll();
		$player->getEnderInventory()->clearAll();
		$player->getEffects()->clear();
		$player->setHealth($player->getMaxHealth());
		$player->getHungerManager()->setFood(20.0);
		$player->getHungerManager()->setSaturation(20.0);

		// Last hotbar slot: leave the arena while waiting for the match to fill up.
		$item = VanillaBlocks::BED()->setColor(DyeColor::RED)->asItem()
			->setCustomName($this->plugin->getLang()->get("lobby.return-item"));
		$tag = $item->getNamedTag();
		$tag->setByte("bw-return", 1);
		$player->getInventory()->setItem(8, $item->setNamedTag($tag));

		$this->sendToLobby($player);
	}

	private function prepareForGame(Player $player, Team $team, int $index = 0): void {
		$player->setGamemode(GameMode::SURVIVAL());
		$player->getInventory()->clearAll();
		$player->getArmorInventory()->clearAll();
		$player->getOffHandInventory()->clearAll();
		$player->getEnderInventory()->clearAll();
		$player->getEffects()->clear();
		$player->setHealth($player->getMaxHealth());
		$player->getHungerManager()->setFood(20.0);
		$player->getHungerManager()->setSaturation(20.0);

		$spawn = $team->getSpawn();
		if ($spawn !== null) {
			$offset = self::SPAWN_OFFSETS[$index % count(self::SPAWN_OFFSETS)];
			$target = $spawn->add($offset[0], 0.0, $offset[1]);
			$player->teleport($target, $spawn->getYaw(), $spawn->getPitch());
		}

		$this->applyStartingKit($player, $team);
		$this->applyUpgrades($player, $team);
	}

	public function applyUpgrades(Player $player, Team $team): void {
		$sharpness = min(1, $team->getUpgrade("sharpness"));
		$inventory = $player->getInventory();

		foreach ($inventory->getContents() as $slot => $item) {
			if (!$item instanceof Sword) {
				continue;
			}

			if ($item->hasEnchantment(VanillaEnchantments::SHARPNESS())) {
				$item->removeEnchantment(VanillaEnchantments::SHARPNESS());
			}

			if ($sharpness > 0) {
				$item->addEnchantment(new EnchantmentInstance(VanillaEnchantments::SHARPNESS(), $sharpness));
			}

			$inventory->setItem($slot, $item);
		}

		$protection = min(4, $team->getUpgrade("protection"));
		$armor = $player->getArmorInventory();

		foreach ($armor->getContents() as $slot => $piece) {
			if (!$piece instanceof Armor) {
				continue;
			}

			if ($piece->hasEnchantment(VanillaEnchantments::PROTECTION())) {
				$piece->removeEnchantment(VanillaEnchantments::PROTECTION());
			}

			if ($protection > 0) {
				$piece->addEnchantment(new EnchantmentInstance(VanillaEnchantments::PROTECTION(), $protection));
			}

			$piece->setUnbreakable(true);
			$armor->setItem($slot, $piece);
		}

		$haste = $team->getUpgrade("haste");
		if ($haste > 0) {
			$player->getEffects()->add(new EffectInstance(VanillaEffects::HASTE(), 20 * 600, min(2, $haste) - 1, false));
		}
	}

	public function applyStartingKit(Player $player, Team $team): void {
		$this->applyTeamLeather($player, $team);
		$player->getInventory()->setItem(0, VanillaItems::WOODEN_SWORD());
	}

	/**
	 * Leather helmet + chestplate always stay team coloured; only leggings and boots are upgraded
	 * by the armour shop.
	 */
	public function applyTeamLeather(Player $player, Team $team): void {
		$color = $team->getColor()->getRgbValue();
		$armor = $player->getArmorInventory();
		$armor->setHelmet(VanillaItems::LEATHER_CAP()->setCustomColor($color));
		$armor->setChestplate(VanillaItems::LEATHER_TUNIC()->setCustomColor($color));
		$armor->setLeggings(VanillaItems::LEATHER_PANTS()->setCustomColor($color));
		$armor->setBoots(VanillaItems::LEATHER_BOOTS()->setCustomColor($color));
	}

	private function initStats(Player $player): void {
		$uuid = $player->getUniqueId()->toString();
		if (!isset($this->matchStats[$uuid])) {
			$this->matchStats[$uuid] = ["kills" => 0, "final_kills" => 0, "beds" => 0];
		}
	}

	private function despawnGolems(): void {
		if (!$this->world->isLoaded()) {
			return;
		}

		foreach ($this->world->getEntities() as $entity) {
			if ($entity instanceof TeamMinion && !$entity->isClosed() && !$entity->isFlaggedForDespawn()) {
				$entity->flagForDespawn();
			}
		}
	}

	private function restorePlacedBlocks(): void {
		if ($this->world->isLoaded()) {
			foreach ($this->placedBlocks as $entry) {
				$this->world->setBlock($entry["position"], $entry["block"]);
			}
		}

		$this->placedBlocks = [];
	}

	public function hideBed(Team $team): void {
		$bed = $team->getBed();
		if ($bed === null || !$this->world->isLoaded()) {
			return;
		}

		$world = $this->world;
		$world->loadChunk($bed->getFloorX() >> 4, $bed->getFloorZ() >> 4);

		$block = $world->getBlockAt($bed->getFloorX(), $bed->getFloorY(), $bed->getFloorZ());
		if (!$block instanceof Bed) {
			return;
		}

		$positions = [$block->getPosition()];
		$other = $block->getOtherHalf();
		if ($other !== null) {
			$positions[] = $other->getPosition();
		}

		$saved = [];
		foreach ($positions as $position) {
			$current = $world->getBlock($position);
			if (!$current instanceof Bed) {
				continue;
			}

			$saved[] = ["position" => new Vector3($position->getFloorX(), $position->getFloorY(), $position->getFloorZ()), "block" => clone $current];
			$world->setBlock($position, VanillaBlocks::AIR());
		}

		$this->hiddenBeds[$team->getKey()] = $saved;
		$team->setBedAlive(false);
	}

	private function restoreHiddenBeds(): void {		if ($this->hiddenBeds === [] || !$this->world->isLoaded()) {
			return;
		}

		foreach ($this->hiddenBeds as $entries) {
			foreach ($entries as $entry) {
				$this->world->setBlock($entry["position"], $entry["block"]);
			}
		}

		$this->hiddenBeds = [];
	}

	public function destroyBed(Team $team, ?Player $breaker = null): void {
		if (!$team->isBedAlive()) {
			return;
		}

		$team->setBedAlive(false);

		$bed = $team->getBed();
		if ($bed !== null && $this->world->isLoaded()) {
			$world = $this->world;
			$world->loadChunk($bed->getFloorX() >> 4, $bed->getFloorZ() >> 4);

			$block = $world->getBlockAt($bed->getFloorX(), $bed->getFloorY(), $bed->getFloorZ());
			if ($block instanceof Bed) {
				$other = $block->getOtherHalf();
				$world->setBlock($block->getPosition(), VanillaBlocks::AIR());

				if ($other !== null) {
					$world->setBlock($other->getPosition(), VanillaBlocks::AIR());
				}
			}
		}

		$lang = $this->plugin->getLang();
		$this->broadcast($breaker === null
			? $lang->message("bed.destroyed-void", ["team" => $team->getDisplayName()])
			: $lang->message("bed.destroyed", [
				"team" => $team->getDisplayName(),
				"player" => $breaker->getName(),
			]));

		$title = $lang->get("bed.title");
		$subtitle = $lang->get("bed.subtitle", ["player" => $breaker?->getName() ?? ""]);
		foreach ($team->getPlayers() as $member) {
			$member->sendTitle($title, $subtitle, 5, 40, 10);
		}

		if ($team->count() === 0) {
			$team->setEliminated(true);
		}
	}

	private function warnIfBedMissing(Team $team): void {
		$bed = $team->getBed();
		if ($bed === null || !$this->world->isLoaded()) {
			return;
		}

		$world = $this->world;
		$world->loadChunk($bed->getFloorX() >> 4, $bed->getFloorZ() >> 4);

		if ($world->getBlockAt($bed->getFloorX(), $bed->getFloorY(), $bed->getFloorZ()) instanceof Bed) {
			return;
		}

		$this->plugin->getLogger()->warning(
			"Arena " . $this->getName() . ": team " . $team->getKey() . " has no bed at "
			. $bed->getFloorX() . "/" . $bed->getFloorY() . "/" . $bed->getFloorZ()
			. " - the map or its backup is missing the bed. Fix the map, then run /bw savebackup " . $this->getName() . "."
		);
	}

	private function verifyBeds(): void {
		if ($this->state !== self::STATE_IN_GAME || !$this->world->isLoaded()) {
			return;
		}

		$world = $this->world;

		foreach ($this->teams as $team) {
			if (!$team->isBedAlive()) {
				continue;
			}

			$bed = $team->getBed();
			if ($bed === null) {
				continue;
			}

			if (!$world->isChunkLoaded($bed->getFloorX() >> 4, $bed->getFloorZ() >> 4)) {
				continue;
			}

			if ($world->getBlockAt($bed->getFloorX(), $bed->getFloorY(), $bed->getFloorZ()) instanceof Bed) {
				continue;
			}

			$this->destroyBed($team);
		}
	}

	private function locationFrom(array $data): ?Location {
		$x = $data["x"] ?? null;
		$y = $data["y"] ?? null;
		$z = $data["z"] ?? null;
		if (!is_numeric($x) || !is_numeric($y) || !is_numeric($z)) {
			return null;
		}

		return new Location((float) $x, (float) $y, (float) $z, $this->world, (float) ($data["yaw"] ?? 0.0), (float) ($data["pitch"] ?? 0.0));
	}

	private function positionFrom(array $data): ?Position {
		$x = $data["x"] ?? null;
		$y = $data["y"] ?? null;
		$z = $data["z"] ?? null;
		if (!is_numeric($x) || !is_numeric($y) || !is_numeric($z)) {
			return null;
		}

		return new Position((float) $x, (float) $y, (float) $z, $this->world);
	}

	private function locationToArray(Location $location): array {
		return [
			"x" => $location->getX(),
			"y" => $location->getY(),
			"z" => $location->getZ(),
			"yaw" => $location->getYaw(),
			"pitch" => $location->getPitch(),
		];
	}
}
