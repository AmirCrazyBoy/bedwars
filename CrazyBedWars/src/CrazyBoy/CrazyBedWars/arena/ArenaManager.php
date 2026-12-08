<?php

declare(strict_types=1);

namespace CrazyBoy\CrazyBedWars\arena;

use CrazyBoy\CrazyBedWars\CrazyBedWars;
use pocketmine\player\Player;
use pocketmine\utils\Config;
use pocketmine\world\World;

class ArenaManager {

	private CrazyBedWars $plugin;
	private Config $config;

	private array $arenas = [];
	private ?\Closure $worldRestorer = null;

	public function __construct(CrazyBedWars $plugin) {
		$this->plugin = $plugin;
		$this->config = new Config($plugin->getDataFolder() . "arenas.yml", Config::YAML, ["arenas" => []]);
	}

	public function load(): void {
		$this->config->reload();
		$this->arenas = [];

		$restored = false;

		$worldManager = $this->plugin->getServer()->getWorldManager();
		foreach ((array) $this->config->get("arenas", []) as $name => $data) {
			if (!is_array($data)) {
				continue;
			}

			$folder = (string) ($data["world"] ?? "");
			$world = $worldManager->getWorldByName($folder);
			if ($world === null && $folder !== "" && $worldManager->isWorldGenerated($folder)) {
				$worldManager->loadWorld($folder);
				$world = $worldManager->getWorldByName($folder);
			}

			if ($world === null) {
				$this->plugin->getLogger()->warning("Arena " . $name . " skipped: world is not loaded.");
				continue;
			}

			$arena = Arena::fromArray($this->plugin, (string) $name, $data, $world);
			if ($arena === null) {
				$this->plugin->getLogger()->warning("Arena " . $name . " skipped: invalid mode.");
				continue;
			}

			$default = $worldManager->getDefaultWorld();
			if ($default !== null && $default->getFolderName() === $folder) {
				$this->plugin->getLogger()->warning("Arena " . $name . ": world \"" . $folder . "\" is the server's default world. Backups and the automatic map reset will NOT work. Change level-name in server.properties.");
			}

			$this->arenas[$arena->getName()] = $arena;

			if ((bool) ($data["dirty"] ?? false)) {
				$resetter = new WorldResetter($this->plugin);
				if ($resetter->restore($arena)) {
					$this->plugin->getLogger()->info("Arena " . $arena->getName() . ": map was left dirty by the last session and has been restored.");
				} else {
					$this->plugin->getLogger()->warning("Arena " . $arena->getName() . ": map was left dirty but could not be restored (missing backup?).");
				}

				$arena->setDirty(false);
				$restored = true;
			}
		}

		if ($restored) {
			$this->save();
		}
	}

	public function save(): void {
		$data = [];
		foreach ($this->arenas as $name => $arena) {
			$data[$name] = $arena->toArray();
		}

		$this->config->set("arenas", $data);
		$this->config->save();
	}

	public function tick(): void {
		foreach ($this->arenas as $arena) {
			$arena->tick();
		}
	}

	public function getArenas(): array {
		return $this->arenas;
	}

	public function getArena(string $name): ?Arena {
		foreach ($this->arenas as $arena) {
			if (strcasecmp($arena->getName(), $name) === 0) {
				return $arena;
			}
		}

		return null;
	}

	public function getArenaByWorld(World $world): ?Arena {
		foreach ($this->arenas as $arena) {
			if ($arena->getWorld() === $world) {
				return $arena;
			}
		}

		return null;
	}

	public function getArenaByPlayer(Player $player): ?Arena {
		foreach ($this->arenas as $arena) {
			if ($arena->hasPlayer($player) || $arena->isSpectator($player)) {
				return $arena;
			}
		}

		return null;
	}

	public function createArena(string $name, ArenaMode $mode, World $world): ?Arena {
		if ($this->getArena($name) !== null) {
			return null;
		}

		$arena = new Arena($this->plugin, $name, $mode, $world);
		$this->arenas[$name] = $arena;

		return $arena;
	}

	public function removeArena(string $name): bool {
		$arena = $this->getArena($name);
		if ($arena === null) {
			return false;
		}

		foreach ($arena->getPlayers() as $player) {
			$arena->removePlayer($player);
		}

		unset($this->arenas[$arena->getName()]);

		return true;
	}

	public function findArena(ArenaMode $mode, int $needed = 1): ?Arena {
		$best = null;
		foreach ($this->arenas as $arena) {
			if ($arena->getMode() !== $mode || !$arena->isReady()) {
				continue;
			}
			if ($arena->getState() === Arena::STATE_IN_GAME || $arena->getState() === Arena::STATE_RESTARTING) {
				continue;
			}
			if ($arena->getMaxPlayers() - $arena->getPlayerCount() < $needed) {
				continue;
			}
			if ($best === null || $arena->getPlayerCount() > $best->getPlayerCount()) {
				$best = $arena;
			}
		}

		return $best;
	}

	public function join(Player $player, Arena $arena, ?Team $team = null): bool {
		$lang = $this->plugin->getLang();

		if ($this->getArenaByPlayer($player) !== null) {
			$player->sendMessage($lang->message("general.already-in-arena"));
			return false;
		}
		if (!$arena->isReady()) {
			$player->sendMessage($lang->message("general.arena-not-found", ["arena" => $arena->getName()]));
			return false;
		}
		if ($arena->getState() === Arena::STATE_IN_GAME || $arena->getState() === Arena::STATE_RESTARTING) {
			$player->sendMessage($lang->message("general.arena-running"));
			return false;
		}
		if ($arena->getPlayerCount() >= $arena->getMaxPlayers()) {
			$player->sendMessage($lang->message("general.arena-full"));
			return false;
		}
		if (!$arena->addPlayer($player, $team)) {
			$player->sendMessage($lang->message("general.team-full"));
			return false;
		}

		return true;
	}

	public function joinMode(Player $player, ArenaMode $mode): bool {
		$lang = $this->plugin->getLang();

		if ($this->getArenaByPlayer($player) !== null) {
			$player->sendMessage($lang->message("general.already-in-arena"));
			return false;
		}

		$hook = $this->plugin->getParty();
		if (!$hook->canQueue($player, $mode)) {
			return false;
		}

		$members = [];
		foreach ($hook->getMembers($player) as $member) {
			if (!$member->isOnline()) {
				continue;
			}
			if ($this->getArenaByPlayer($member) === null) {
				$members[] = $member;
			}
		}
		if ($members === []) {
			$members = [$player];
		}

		$arena = $this->findArena($mode, count($members));
		if ($arena === null) {
			$player->sendMessage($lang->message("general.no-free-arena", ["mode" => $lang->get($mode->getLabelKey())]));
			return false;
		}

		$team = $arena->findTeamFor(count($members));
		if ($team === null) {
			$player->sendMessage($lang->message("general.team-full"));
			return false;
		}

		if (!$arena->addPlayers($members, $team)) {
			$player->sendMessage($lang->message("general.arena-full"));
			return false;
		}

		if (count($members) > 1) {
			$message = $lang->message("party.placed", ["arena" => $arena->getName()]);
			foreach ($members as $member) {
				$member->sendMessage($message);
			}
		}

		return true;
	}

	public function leave(Player $player): bool {
		$arena = $this->getArenaByPlayer($player);
		if ($arena === null) {
			$player->sendMessage($this->plugin->getLang()->message("general.not-in-arena"));
			return false;
		}

		if ($arena->isSpectator($player)) {
			$arena->removeSpectator($player);

			return true;
		}

		$arena->removePlayer($player);

		return true;
	}

	public function setWorldRestorer(?\Closure $worldRestorer): void {
		$this->worldRestorer = $worldRestorer;
	}

	public function restoreWorld(Arena $arena): void {
		if ($this->worldRestorer !== null) {
			($this->worldRestorer)($arena);
		}
	}
}
