<?php

declare(strict_types=1);

namespace CrazyBoy\CrazyBedWars;

use CrazyBoy\CrazyBedWars\arena\Arena;
use CrazyBoy\CrazyBedWars\arena\Team;
use CrazyBoy\CrazyBedWars\entity\ArenaGolem;
use CrazyBoy\CrazyBedWars\entity\ArenaSilverfish;
use CrazyBoy\CrazyBedWars\entity\TeamMinion;
use CrazyBoy\CrazyBedWars\form\TeleporterForm;
use pocketmine\block\Bed;
use pocketmine\block\Block;
use pocketmine\block\Chest;
use pocketmine\block\Concrete;
use pocketmine\block\EnderChest;
use pocketmine\block\Planks;
use pocketmine\block\Wool;
use pocketmine\block\inventory\EnderChestInventory;
use pocketmine\block\tile\Chest as TileChest;
use pocketmine\block\tile\EnderChest as TileEnderChest;
use pocketmine\block\VanillaBlocks;
use pocketmine\entity\effect\EffectInstance;
use pocketmine\entity\effect\VanillaEffects;
use pocketmine\entity\Location;
use pocketmine\entity\object\PrimedTNT;
use pocketmine\entity\projectile\Egg;
use pocketmine\entity\projectile\Projectile;
use pocketmine\entity\projectile\Snowball;
use pocketmine\entity\Villager;
use pocketmine\event\block\BlockBreakEvent;
use pocketmine\event\block\BlockPlaceEvent;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\event\entity\EntityEffectAddEvent;
use pocketmine\event\entity\EntityEffectRemoveEvent;
use pocketmine\event\entity\EntityDespawnEvent;
use pocketmine\event\entity\EntityExplodeEvent;
use pocketmine\event\entity\ProjectileHitBlockEvent;
use pocketmine\event\entity\ProjectileHitEntityEvent;
use pocketmine\event\Listener;
use pocketmine\event\player\PlayerBedEnterEvent;
use pocketmine\event\player\PlayerChatEvent;
use pocketmine\event\player\PlayerDeathEvent;
use pocketmine\event\player\PlayerDropItemEvent;
use pocketmine\event\player\PlayerEntityInteractEvent;
use pocketmine\event\player\PlayerItemConsumeEvent;
use pocketmine\event\player\PlayerInteractEvent;
use pocketmine\event\player\PlayerItemUseEvent;
use pocketmine\event\player\PlayerMoveEvent;
use pocketmine\event\player\PlayerQuitEvent;
use pocketmine\event\player\PlayerRespawnEvent;
use pocketmine\item\Axe;
use pocketmine\item\Item;
use pocketmine\item\Pickaxe;
use pocketmine\item\Sword;
use pocketmine\item\ToolTier;
use pocketmine\item\VanillaItems;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\MobArmorEquipmentPacket;
use pocketmine\network\mcpe\protocol\types\inventory\ItemStackWrapper;
use pocketmine\player\GameMode;
use pocketmine\player\Player;
use pocketmine\scheduler\ClosureTask;
use pocketmine\world\Explosion;
use pocketmine\world\particle\FlameParticle;
use pocketmine\world\particle\HugeExplodeParticle;
use pocketmine\world\Position;
use pocketmine\world\World;

class EventListener implements Listener {

	private const TAG_TNT = "bw-tnt";
	private const TAG_FIREBALL = "bw-fireball";
	private const TAG_BRIDGE_EGG = "bw-bridge-egg";
	private const TAG_POTION = "bw-potion";
	private const TAG_GOLEM = "bw-golem";
	private const TAG_SILVERFISH = "bw-silverfish";
	private const TAG_RETURN = "bw-return";
	private const TAG_SPECTATE = "bw-spectate";
	private const TAG_PLAY_AGAIN = "bw-play-again";

	private const BASE_RADIUS = 12.0;
	private const TRAP_COOLDOWN = 30;

	private const EXPLOSION_DAMAGE_FACTOR = 0.35;
	private const EXPLOSION_DAMAGE_CAP = 6.0;
	/** Fireballs deal half of the normal explosion damage. */
	private const FIREBALL_DAMAGE_FACTOR = 0.5;
	private const FIREBALL_RADIUS = 4.0;
	private const FIREBALL_SPEED = 1.4;
	private const FIREBALL_COOLDOWN = 0.4;
	private const TNT_RADIUS = 4.0;

	private CrazyBedWars $plugin;

	private array $deathSnapshots = [];
	private array $respawnTasks = [];
	private array $tntOwners = [];
	private array $fireballs = [];
	private array $fireballCooldowns = [];
	private array $bridgeEggs = [];

	public function __construct(CrazyBedWars $plugin) {
		$this->plugin = $plugin;
	}

	public function onChat(PlayerChatEvent $event): void {
		if ($event->isCancelled()) {
			return;
		}

		$player = $event->getPlayer();
		$manager = $this->plugin->getArenaManager();
		$arena = $manager->getArenaByPlayer($player);

		if ($arena === null) {
			$recipients = [];
			foreach ($event->getRecipients() as $recipient) {
				if ($recipient instanceof Player && $manager->getArenaByPlayer($recipient) !== null) {
					continue;
				}
				$recipients[] = $recipient;
			}
			$event->setRecipients($recipients);
			return;
		}

		$event->cancel();

		$team = $arena->getTeamByPlayer($player);
		$message = $this->plugin->getLang()->get("chat.format", [
			"arena" => $arena->getName(),
			"team" => $team === null ? "" : $team->getDisplayName(),
			"player" => $player->getName(),
			"message" => $event->getMessage(),
		]);

		foreach ($arena->getPlayers() as $member) {
			$member->sendMessage($message);
		}
	}

	public function onEntityDespawn(EntityDespawnEvent $event): void {
		$id = $event->getEntity()->getId();
		unset($this->tntOwners[$id], $this->fireballs[$id]);
	}

	public function onEntityDamage(EntityDamageEvent $event): void {
		$entity = $event->getEntity();

		if ($entity instanceof Player) {
			$arena = $this->plugin->getArenaManager()->getArenaByPlayer($entity);
			if ($arena === null) {
				return;
			}

			if ($arena->getState() !== Arena::STATE_IN_GAME) {
				$event->cancel();

				return;
			}

			$cause = $event->getCause();
			if ($cause === EntityDamageEvent::CAUSE_ENTITY_EXPLOSION || $cause === EntityDamageEvent::CAUSE_BLOCK_EXPLOSION) {
				// Explosions are meant to knock players around, not delete their health bar.
				$damage = min($event->getBaseDamage() * self::EXPLOSION_DAMAGE_FACTOR, self::EXPLOSION_DAMAGE_CAP);

				// Our fireball explosion uses the thrower as its source, TNT uses the primed TNT,
				// so a player damager here means it was a fireball.
				if ($event instanceof EntityDamageByEntityEvent && $event->getDamager() instanceof Player) {
					$damage *= self::FIREBALL_DAMAGE_FACTOR;
				}

				$event->setBaseDamage($damage);
			}

			return;
		}

		if (!$entity instanceof Villager || !$this->plugin->getShopVillager()->isShopVillager($entity)) {
			return;
		}

		$event->cancel();

		if (!$event instanceof EntityDamageByEntityEvent) {
			return;
		}

		$damager = $event->getDamager();
		if ($damager instanceof Player) {
			$this->plugin->getShopVillager()->handleInteract($damager, $entity);
		}
	}

	public function onEffectAdd(EntityEffectAddEvent $event): void {
		$entity = $event->getEntity();
		if ($entity instanceof Player && $event->getEffect()->getType() === VanillaEffects::INVISIBILITY()) {
			$this->sendArmorToViewers($entity, false);
		}
	}

	public function onEffectRemove(EntityEffectRemoveEvent $event): void {
		$entity = $event->getEntity();
		if ($entity instanceof Player && $event->getEffect()->getType() === VanillaEffects::INVISIBILITY()) {
			$this->sendArmorToViewers($entity, true);
		}
	}

	/**
	 * Bedrock keeps rendering armour on an invisible player, so the equipment has to be faked for
	 * every viewer: air while the invisibility potion is running, the real pieces afterwards.
	 */
	private function sendArmorToViewers(Player $player, bool $visible): void {
		if (!$player->isOnline()) {
			return;
		}

		try {
			$converter = $player->getNetworkSession()->getTypeConverter();
			$armor = $player->getArmorInventory();
			$air = VanillaItems::AIR();

			$wrap = static fn(Item $item): ItemStackWrapper => ItemStackWrapper::legacy($converter->coreItemStackToNet($item));

			$packet = MobArmorEquipmentPacket::create(
				$player->getId(),
				$wrap($visible ? $armor->getHelmet() : $air),
				$wrap($visible ? $armor->getChestplate() : $air),
				$wrap($visible ? $armor->getLeggings() : $air),
				$wrap($visible ? $armor->getBoots() : $air),
				$wrap($air)
			);

			foreach ($player->getWorld()->getPlayers() as $viewer) {
				if ($viewer === $player) {
					continue;
				}

				$viewer->getNetworkSession()->sendDataPacket($packet);
			}
		} catch (\Throwable $e) {
			$this->plugin->getLogger()->debug("Could not sync armour visibility for " . $player->getName() . ": " . $e->getMessage());
		}
	}

	public function onBedEnter(PlayerBedEnterEvent $event): void {
		if ($this->plugin->getArenaManager()->getArenaByWorld($event->getPlayer()->getWorld()) !== null) {
			$event->cancel();
		}
	}

	public function onDamage(EntityDamageByEntityEvent $event): void {
		$victim = $event->getEntity();
		if (!$victim instanceof Player) {
			return;
		}

		$arena = $this->plugin->getArenaManager()->getArenaByPlayer($victim);
		if ($arena === null) {
			return;
		}

		if ($arena->getState() !== Arena::STATE_IN_GAME) {
			$event->cancel();

			return;
		}

		$damager = $this->resolveDamager($event->getDamager());
		if ($damager === null || $damager === $victim) {
			return;
		}

		$victimTeam = $arena->getTeamByPlayer($victim);
		$damagerTeam = $arena->getTeamByPlayer($damager);
		if ($victimTeam === null || $damagerTeam === null) {
			return;
		}

		if ($victimTeam === $damagerTeam) {
			$event->cancel();
			return;
		}

		$protection = $victimTeam->getUpgrade("protection");
		if ($protection > 0) {
			$event->setBaseDamage($event->getBaseDamage() * (1.0 - min(0.32, 0.08 * $protection)));
		}
	}

	public function onDeath(PlayerDeathEvent $event): void {
		$player = $event->getPlayer();
		$arena = $this->plugin->getArenaManager()->getArenaByPlayer($player);
		if ($arena === null) {
			return;
		}

		$event->setDrops([]);
		$event->setXpDropAmount(0);
		$event->setDeathMessage("");

		$lang = $this->plugin->getLang();
		$stats = $this->plugin->getStats();
		$team = $arena->getTeamByPlayer($player);
		$killer = $this->resolveKiller($player);
		$final = $team !== null && !$team->isBedAlive();
		$uuid = $player->getUniqueId()->toString();

		$stats->addDeath($player);

		if ($killer !== null && $killer !== $player) {
			$arena->addKill($killer);
			$stats->addKill($killer);

			if ($final) {
				$arena->addFinalKill($killer);
				$stats->addFinalKill($killer);
			}

			if ($this->plugin->getArenaManager()->getArenaByPlayer($killer) === $arena) {
				$this->transferResources($player, $killer);
			}
		}

		if ($final) {
			$stats->addFinalDeath($player);
			unset($this->deathSnapshots[$uuid]);

			$arena->broadcast($lang->message($killer === null ? "kill.final-void" : "kill.final", [
				"victim" => $player->getName(),
				"killer" => $killer?->getName() ?? "",
			]));

			$arena->handleFinalDeath($player);

			if ($team !== null && $team->count() === 0) {
				$team->setEliminated(true);
			}

			return;
		}

		$this->deathSnapshots[$uuid] = $this->snapshotInventory($player);

		$arena->broadcast($lang->message($killer === null ? "kill.void" : "kill.normal", [
			"victim" => $player->getName(),
			"killer" => $killer?->getName() ?? "",
		]));
	}

	/**
	 * Moves the victim's resources (iron, gold, diamond, emerald) straight into the killer's
	 * inventory instead of dropping them on the ground. Anything that does not fit is dropped
	 * at the killer's feet.
	 */
	private function transferResources(Player $victim, Player $killer): void {
		$inventory = $victim->getInventory();

		$types = [
			VanillaItems::IRON_INGOT()->getTypeId() => "iron",
			VanillaItems::GOLD_INGOT()->getTypeId() => "gold",
			VanillaItems::DIAMOND()->getTypeId() => "diamond",
			VanillaItems::EMERALD()->getTypeId() => "emerald",
		];

		$loot = [];
		$items = [];

		foreach ($inventory->getContents() as $slot => $item) {
			$key = $types[$item->getTypeId()] ?? null;
			if ($key === null) {
				continue;
			}

			$loot[$key] = ($loot[$key] ?? 0) + $item->getCount();
			$items[] = $item;
			$inventory->setItem($slot, VanillaItems::AIR());
		}

		if ($items === []) {
			return;
		}

		foreach ($killer->getInventory()->addItem(...$items) as $item) {
			$killer->getWorld()->dropItem($killer->getPosition(), $item);
		}

		$lang = $this->plugin->getLang();
		$parts = [];
		foreach ($loot as $key => $count) {
			$parts[] = $count . " " . $lang->get("shop.item." . $key);
		}

		$killer->sendMessage($lang->message("kill.resources", [
			"loot" => implode(", ", $parts),
			"victim" => $victim->getName(),
		]));
	}

	public function onRespawn(PlayerRespawnEvent $event): void {
		$player = $event->getPlayer();

		if ($this->plugin->hasQueuedLobbyRespawn($player)) {
			$this->plugin->clearQueuedLobbyRespawn($player);
			unset($this->deathSnapshots[$player->getUniqueId()->toString()]);
			$this->respawnToServerLobby($event);

			return;
		}

		$arena = $this->plugin->getArenaManager()->getArenaByPlayer($player);
		if ($arena === null) {
			return;
		}

		if ($arena->isPendingSpectator($player)) {
			$team = $arena->getPendingSpectatorTeam($player);
			$spawn = $team?->getSpawn();
			if ($spawn !== null) {
				$event->setRespawnPosition($spawn);
			}

			$arena->startSpectating($player);

			return;
		}

		$team = $arena->getTeamByPlayer($player);
		if ($team === null) {
			return;
		}

		$spawn = $team->getSpawn();
		if ($spawn !== null) {
			$event->setRespawnPosition($spawn);
		}

		$uuid = $player->getUniqueId()->toString();
		$snapshot = $this->deathSnapshots[$uuid] ?? null;
		unset($this->deathSnapshots[$uuid]);

		$this->startRespawnCountdown($player, $arena, $team, $snapshot);
	}

	private function respawnToServerLobby(PlayerRespawnEvent $event): void {
		$default = $this->plugin->getServer()->getWorldManager()->getDefaultWorld();
		if ($default === null || !$default->isLoaded()) {
			return;
		}

		try {
			$event->setRespawnPosition($default->getSafeSpawn());
		} catch (\Throwable $e) {
			$event->setRespawnPosition($default->getSpawnLocation());
		}
	}

	public function onBreak(BlockBreakEvent $event): void {
		$player = $event->getPlayer();
		$arena = $this->plugin->getArenaManager()->getArenaByPlayer($player);
		if ($arena === null) {
			return;
		}

		$block = $event->getBlock();
		$position = $block->getPosition();
		if ($position->getWorld() !== $arena->getWorld()) {
			return;
		}

		if ($block instanceof Bed) {
			$team = $arena->getTeamByBed($position);
			if ($team === null) {
				$event->cancel();
				return;
			}

			if ($arena->getTeamByPlayer($player) === $team) {
				$event->cancel();
				$player->sendMessage($this->plugin->getLang()->message("bed.own"));
				return;
			}

			if (!$team->isBedAlive()) {
				$event->cancel();
				return;
			}

			$arena->addBedBroken($player);
			$this->plugin->getStats()->addBedBroken($player);

			$event->setDrops([]);
			$event->cancel();
			$arena->destroyBed($team, $player);

			return;
		}

		$hash = World::blockHash($position->getFloorX(), $position->getFloorY(), $position->getFloorZ());
		if (!$arena->isPlacedBlock($hash)) {
			$event->cancel();
			$player->sendMessage($this->plugin->getLang()->message("bed.protected"));
			return;
		}

		$arena->recordBlock(new Vector3($position->getFloorX(), $position->getFloorY(), $position->getFloorZ()), clone $block);
	}

	public function onBlockInteract(PlayerInteractEvent $event): void {
		if ($event->getAction() !== PlayerInteractEvent::RIGHT_CLICK_BLOCK) {
			return;
		}

		$player = $event->getPlayer();

		if ($this->handleUtilityItem($player, $event->getItem())) {
			$event->cancel();

			return;
		}

		if ($player->isSneaking()) {
			return;
		}

		$block = $event->getBlock();
		$world = $block->getPosition()->getWorld();
		$arena = $this->plugin->getArenaManager()->getArenaByWorld($world);
		if ($arena === null || $arena->getState() === Arena::STATE_RESTARTING) {
			return;
		}

		$tag = $event->getItem()->getNamedTag();
		if ($arena->getState() === Arena::STATE_IN_GAME) {
			if ($tag->getByte(self::TAG_FIREBALL, 0) === 1) {
				$event->cancel();
				if ($this->launchFireball($player)) {
					$this->consumeItem($player);
				}

				return;
			}

			if ($tag->getByte(self::TAG_BRIDGE_EGG, 0) === 1) {
				$event->cancel();
				$this->launchBridgeEgg($player, $arena);
				$this->consumeItem($player);

				return;
			}

			if ($tag->getByte(self::TAG_GOLEM, 0) === 1) {
				$event->cancel();
				if ($this->spawnMinion($player, $arena, ArenaGolem::class, "golem.spawned")) {
					$this->consumeItem($player);
				}

				return;
			}

			if ($tag->getByte(self::TAG_SILVERFISH, 0) === 1) {
				$event->cancel();
				if ($this->spawnMinion($player, $arena, ArenaSilverfish::class, "silverfish.spawned")) {
					$this->consumeItem($player);
				}

				return;
			}
		}

		if (!$block instanceof Chest && !$block instanceof EnderChest) {
			return;
		}

		// Never cancel this interaction. A cancelled interact makes PocketMine resync the clicked
		// block right away, and the client drops the container it just opened - which then leaves
		// a window open server side that the client never had, blocking every later GUI.
		// Vanilla opens the container when it can; otherwise we open it ourselves one tick later
		// (chests stay usable with a block above them, and maps converted without tile entities
		// still get a working container).
		$position = $block->getPosition();
		$ender = $block instanceof EnderChest;

		$this->plugin->getScheduler()->scheduleDelayedTask(new ClosureTask(function () use ($player, $world, $position, $ender): void {
			if (!$player->isOnline() || !$world->isLoaded()) {
				return;
			}

			if ($player->getEyePos()->distanceSquared($position->add(0.5, 0.5, 0.5)) > 64.0) {
				return;
			}

			if ($player->getCurrentWindow() !== null) {
				return;
			}

			$this->openContainer($player, $world, $position, $ender);
		}), 1);
	}

	private function openContainer(Player $player, World $world, Position $position, bool $ender, bool $retry = false): void {
		try {
			$tile = $world->getTile($position);
			$created = false;

			if ($ender) {
				if (!$tile instanceof TileEnderChest) {
					$tile = new TileEnderChest($world, $position);
					$world->addTile($tile);
					$created = true;
				}
			} elseif (!$tile instanceof TileChest) {
				$tile = new TileChest($world, $position);
				$world->addTile($tile);
				$created = true;
			}

			if ($created && !$retry) {
				// Creating the tile schedules a block update for this exact position. Let it settle
				// before the window is opened, so nothing refreshes the block under the open GUI.
				$this->plugin->getScheduler()->scheduleDelayedTask(new ClosureTask(function () use ($player, $world, $position, $ender): void {
					if (!$player->isOnline() || !$world->isLoaded()) {
						return;
					}

					$this->openContainer($player, $world, $position, $ender, true);
				}), 2);

				return;
			}

			if ($ender) {
				/** @var TileEnderChest $tile */
				$tile->setViewerCount($tile->getViewerCount() + 1);
				$player->setCurrentWindow(new EnderChestInventory($position, $player->getEnderInventory()));

				if ($player->getCurrentWindow() === null) {
					$tile->setViewerCount(max(0, $tile->getViewerCount() - 1));
				}

				return;
			}

			/** @var TileChest $tile */
			$this->plugin->getLogger()->debug("Opening chest at " . $position->getFloorX() . "/" . $position->getFloorY() . "/" . $position->getFloorZ() . ($created ? " (tile was missing and has been created)" : ""));
			$player->setCurrentWindow($tile->getInventory());
		} catch (\Throwable $e) {
			$this->plugin->getLogger()->warning("Could not open container at " . $position->getFloorX() . "/" . $position->getFloorY() . "/" . $position->getFloorZ() . ": " . $e->getMessage());
		}
	}

	public function onExplode(EntityExplodeEvent $event): void {
		$arena = $this->plugin->getArenaManager()->getArenaByWorld($event->getPosition()->getWorld());
		if ($arena === null) {
			return;
		}

		$allowed = [];
		foreach ($event->getBlockList() as $block) {
			if (!$this->isBlastBreakable($block)) {
				continue;
			}

			$position = $block->getPosition();
			$hash = World::blockHash($position->getFloorX(), $position->getFloorY(), $position->getFloorZ());
			if (!$arena->isPlacedBlock($hash)) {
				continue;
			}

			$allowed[] = $block;
		}

		$event->setBlockList($allowed);
		$event->setIgnitions([]);

		if ($event->getEntity() instanceof PrimedTNT) {
			$center = $event->getPosition();
			$knockback = $this->plugin->getKnockback("tnt", 0.75, 1.25);

			// One tick later, so this replaces the weak push PocketMine adds on its own.
			$this->plugin->getScheduler()->scheduleDelayedTask(new ClosureTask(function () use ($center, $knockback): void {
				$this->applyExplosionKnockback($center, self::TNT_RADIUS, $knockback["horizontal"], $knockback["vertical"]);
			}), 1);
		}
	}

	/**
	 * Blocks an explosion may destroy, mirroring the reference BedWars plugin: only cheap building
	 * blocks go, everything else (glass, obsidian, beds, map blocks) survives.
	 */
	private function isBlastBreakable(Block $block): bool {
		if ($block instanceof Wool || $block instanceof Concrete || $block instanceof Planks) {
			return true;
		}

		// End stone has no dedicated block class in PocketMine, so compare by type id.
		return $block->getTypeId() === VanillaBlocks::END_STONE()->getTypeId();
	}

	public function onPlace(BlockPlaceEvent $event): void {
		$player = $event->getPlayer();
		$arena = $this->plugin->getArenaManager()->getArenaByPlayer($player);
		if ($arena === null || $player->getWorld() !== $arena->getWorld()) {
			return;
		}

		$positions = [];
		foreach ($event->getTransaction()->getBlocks() as $blockData) {
			$positions[] = [(int) $blockData[0], (int) $blockData[1], (int) $blockData[2]];
		}
		if ($positions === []) {
			return;
		}

		$item = $event->getItem();
		if ($item->getNamedTag()->getByte(self::TAG_TNT, 0) === 1) {
			$event->cancel();

			[$x, $y, $z] = $positions[0];
			$this->spawnTNT($player, $arena, $x, $y, $z);
			$this->consumeItem($player);

			return;
		}

		foreach ($positions as [$x, $y, $z]) {
			$arena->addPlacedBlock(new Vector3($x, $y, $z));
		}
	}

	public function onDropItem(PlayerDropItemEvent $event): void {
		$tag = $event->getItem()->getNamedTag();
		if ($tag->getByte(self::TAG_RETURN, 0) === 1 || $tag->getByte(self::TAG_SPECTATE, 0) === 1 || $tag->getByte(self::TAG_PLAY_AGAIN, 0) === 1) {
			$event->cancel();
		}
	}

	/**
	 * Handles the menu items handed out in the waiting lobby and in spectator mode.
	 */
	private function handleUtilityItem(Player $player, Item $item): bool {
		$tag = $item->getNamedTag();

		if ($tag->getByte(self::TAG_RETURN, 0) === 1) {
			$this->plugin->getArenaManager()->leave($player);

			return true;
		}

		if ($tag->getByte(self::TAG_SPECTATE, 0) === 1) {
			$arena = $this->plugin->getArenaManager()->getArenaByPlayer($player);
			if ($arena !== null && $arena->isSpectator($player)) {
				(new TeleporterForm($this->plugin))->open($player, $arena);
			}

			return true;
		}

		if ($tag->getByte(self::TAG_PLAY_AGAIN, 0) === 1) {
			$this->playAgain($player);

			return true;
		}

		return false;
	}

	private function playAgain(Player $player): void {
		$arena = $this->plugin->getArenaManager()->getArenaByPlayer($player);
		if ($arena === null) {
			return;
		}

		$mode = $arena->getMode();
		$this->plugin->getArenaManager()->leave($player);
		$this->plugin->getArenaManager()->joinMode($player, $mode);
	}

	public function onItemUse(PlayerItemUseEvent $event): void {
		$player = $event->getPlayer();

		if ($this->handleUtilityItem($player, $event->getItem())) {
			$event->cancel();

			return;
		}

		$arena = $this->plugin->getArenaManager()->getArenaByPlayer($player);
		if ($arena === null || $arena->getState() !== Arena::STATE_IN_GAME) {
			return;
		}

		$tag = $event->getItem()->getNamedTag();

		if ($tag->getByte(self::TAG_FIREBALL, 0) === 1) {
			$event->cancel();
			if ($this->launchFireball($player)) {
				$this->consumeItem($player);
			}
			return;
		}

		if ($tag->getByte(self::TAG_BRIDGE_EGG, 0) === 1) {
			$event->cancel();
			$this->launchBridgeEgg($player, $arena);
			$this->consumeItem($player);
			return;
		}

		if ($tag->getByte(self::TAG_GOLEM, 0) === 1) {
			$event->cancel();
			if ($this->spawnMinion($player, $arena, ArenaGolem::class, "golem.spawned")) {
				$this->consumeItem($player);
			}
			return;
		}

		if ($tag->getByte(self::TAG_SILVERFISH, 0) === 1) {
			$event->cancel();
			if ($this->spawnMinion($player, $arena, ArenaSilverfish::class, "silverfish.spawned")) {
				$this->consumeItem($player);
			}
		}
	}

	public function onProjectileHitBlock(ProjectileHitBlockEvent $event): void {
		$this->explodeFireball($event->getEntity());
	}

	public function onProjectileHitEntity(ProjectileHitEntityEvent $event): void {
		$this->explodeFireball($event->getEntity());
	}

	public function onConsume(PlayerItemConsumeEvent $event): void {
		$player = $event->getPlayer();
		if ($this->plugin->getArenaManager()->getArenaByPlayer($player) === null) {
			return;
		}

		$key = $event->getItem()->getNamedTag()->getString(self::TAG_POTION, "");
		if ($key === "") {
			return;
		}

		$event->cancel();

		$effect = match ($key) {
			"speed" => new EffectInstance(VanillaEffects::SPEED(), 20 * 45, 1),
			"jump" => new EffectInstance(VanillaEffects::JUMP_BOOST(), 20 * 45, 4),
			"invisibility" => new EffectInstance(VanillaEffects::INVISIBILITY(), 20 * 30, 0),
			default => null,
		};

		if ($effect !== null) {
			$player->getEffects()->add($effect);
		}

		$this->consumeItem($player);
	}

	public function onMove(PlayerMoveEvent $event): void {
		$player = $event->getPlayer();
		$arena = $this->plugin->getArenaManager()->getArenaByPlayer($player);
		if ($arena === null) {
			return;
		}

		$from = $event->getFrom();
		$to = $event->getTo();

		if ($arena->getState() !== Arena::STATE_IN_GAME) {
			$lobbyVoid = $arena->getLobbyVoidY();
			if ($lobbyVoid !== null && $to->getY() < $lobbyVoid) {
				$arena->returnToLobby($player);
			}

			return;
		}

		if ($to->getY() < $arena->getVoidY()) {
			if ($player->getGamemode() !== GameMode::SPECTATOR()) {
				$player->attack(new EntityDamageEvent($player, EntityDamageEvent::CAUSE_VOID, 1000.0));
			}
			return;
		}

		if ($from->getFloorX() === $to->getFloorX() && $from->getFloorY() === $to->getFloorY() && $from->getFloorZ() === $to->getFloorZ()) {
			return;
		}

		$team = $arena->getTeamByPlayer($player);
		if ($team === null) {
			return;
		}

		$lang = $this->plugin->getLang();

		foreach ($arena->getTeams() as $other) {
			$spawn = $other->getSpawn();
			if ($spawn === null || $spawn->distanceSquared($to) > self::BASE_RADIUS * self::BASE_RADIUS) {
				continue;
			}

			if ($other === $team) {
				if ($other->getUpgrade("heal-pool") > 0 && !$player->getEffects()->has(VanillaEffects::REGENERATION())) {
					$player->getEffects()->add(new EffectInstance(VanillaEffects::REGENERATION(), 60, 0, false));
				}
				continue;
			}

			if (!$other->isTrapArmed() || $other->getTrapUntil() > time()) {
				continue;
			}

			$other->setTrapArmed(false);
			$other->setTrapUntil(time() + self::TRAP_COOLDOWN);

			$player->getEffects()->add(new EffectInstance(VanillaEffects::BLINDNESS(), 100, 0));
			$player->getEffects()->add(new EffectInstance(VanillaEffects::SLOWNESS(), 60, 0));
			$player->sendMessage($lang->message("trap.triggered", ["team" => $other->getDisplayName()]));

			foreach ($other->getPlayers() as $member) {
				$member->sendMessage($lang->message("trap.alert", ["player" => $player->getName()]));
			}
		}
	}

	public function onEntityInteract(PlayerEntityInteractEvent $event): void {
		$entity = $event->getEntity();
		$villager = $this->plugin->getShopVillager();

		if (!$villager->isShopVillager($entity)) {
			return;
		}

		$event->cancel();
		$villager->handleInteract($event->getPlayer(), $entity);
	}

	public function onQuit(PlayerQuitEvent $event): void {
		$player = $event->getPlayer();
		$uuid = $player->getUniqueId()->toString();
		unset($this->deathSnapshots[$uuid]);
		$this->cancelRespawnCountdown($uuid);
		$this->plugin->clearQueuedLobbyRespawn($player);

		if ($this->plugin->getArenaManager()->getArenaByPlayer($player) !== null) {
			$this->plugin->getArenaManager()->leave($player);
		}
	}

	private function resolveDamager(?object $damager): ?Player {
		if ($damager instanceof Player) {
			return $damager;
		}

		if ($damager instanceof PrimedTNT) {
			$owner = $this->tntOwners[$damager->getId()] ?? null;

			return $owner instanceof Player ? $owner : null;
		}

		if ($damager instanceof Projectile) {
			$owner = $damager->getOwningEntity();

			return $owner instanceof Player ? $owner : null;
		}

		return null;
	}

	private function resolveKiller(Player $player): ?Player {
		$cause = $player->getLastDamageCause();
		if (!$cause instanceof EntityDamageByEntityEvent) {
			return null;
		}

		return $this->resolveDamager($cause->getDamager());
	}

	private function snapshotInventory(Player $player): array {
		$tools = [];
		$sword = null;

		foreach ($player->getInventory()->getContents() as $slot => $item) {
			if ($item instanceof Pickaxe || $item instanceof Axe) {
				$tools[$slot] = $item;
			} elseif ($item instanceof Sword && $sword === null) {
				$sword = $item;
			}
		}

		return [
			"armor" => $player->getArmorInventory()->getContents(),
			"tools" => $tools,
			"sword" => $sword,
		];
	}

	private function startRespawnCountdown(Player $player, Arena $arena, Team $team, ?array $snapshot): void {
		$delay = $this->plugin->getRespawnDelay();
		$uuid = $player->getUniqueId()->toString();

		$player->setGamemode(GameMode::SPECTATOR());
		$spawn = $team->getSpawn();
		if ($spawn !== null) {
			$player->teleport($spawn, $spawn->getYaw(), $spawn->getPitch());
		}

		$this->cancelRespawnCountdown($uuid);
		$this->sendRespawnTitle($player, $delay);

		$remaining = $delay;
		$this->respawnTasks[$uuid] = $this->plugin->getScheduler()->scheduleRepeatingTask(new ClosureTask(function () use ($player, $arena, $team, $snapshot, $uuid, &$remaining): void {
			if (!$player->isOnline()) {
				$this->cancelRespawnCountdown($uuid);
				return;
			}

			if ($this->plugin->getArenaManager()->getArenaByPlayer($player) !== $arena || $arena->getState() !== Arena::STATE_IN_GAME) {
				$this->cancelRespawnCountdown($uuid);
				return;
			}

			$remaining--;

			if ($remaining > 0) {
				$this->sendRespawnTitle($player, $remaining);
				return;
			}

			$this->cancelRespawnCountdown($uuid);

			$player->setGamemode(GameMode::SURVIVAL);
			$player->setHealth($player->getMaxHealth());
			$player->getHungerManager()->setFood(20.0);
			$player->getHungerManager()->setSaturation(20.0);

			$spawn = $team->getSpawn();
			if ($spawn !== null) {
				$player->teleport($spawn, $spawn->getYaw(), $spawn->getPitch());
			}

			$this->applyRespawnKit($player, $arena, $team, $snapshot);
		}), 20);
	}

	private function sendRespawnTitle(Player $player, int $seconds): void {
		$player->sendTitle(
			$this->plugin->getLang()->get("respawn.title"),
			$this->plugin->getLang()->get("respawn.subtitle", ["time" => $seconds]),
			0,
			25,
			5
		);
	}

	private function cancelRespawnCountdown(string $uuid): void {
		if (!isset($this->respawnTasks[$uuid])) {
			return;
		}

		$this->respawnTasks[$uuid]->cancel();
		unset($this->respawnTasks[$uuid]);
	}

	private function applyRespawnKit(Player $player, Arena $arena, Team $team, ?array $snapshot): void {
		$inventory = $player->getInventory();
		$armor = $player->getArmorInventory();
		$inventory->clearAll();
		$armor->clearAll();

		if ($snapshot !== null) {
			foreach ($snapshot["armor"] as $slot => $item) {
				$armor->setItem($slot, $item);
			}

			foreach ($snapshot["tools"] as $slot => $item) {
				$inventory->setItem($slot, $this->downgradeTool($item));
			}

			$sword = $snapshot["sword"];
			if ($sword instanceof Sword) {
				$inventory->setItem(0, $sword);
			}
		}

		if ($inventory->getItem(0)->isNull()) {
			$inventory->setItem(0, VanillaItems::WOODEN_SWORD());
		}

		if ($armor->getHelmet()->isNull()) {
			$arena->applyTeamLeather($player, $team);
		}

		$arena->applyUpgrades($player, $team);
	}

	private function downgradeTool(Item $item): Item {
		if (!$item instanceof Pickaxe && !$item instanceof Axe) {
			return $item;
		}

		$pickaxe = $item instanceof Pickaxe;

		return match ($item->getTier()) {
			ToolTier::NETHERITE => $pickaxe ? VanillaItems::DIAMOND_PICKAXE() : VanillaItems::DIAMOND_AXE(),
			ToolTier::DIAMOND => $pickaxe ? VanillaItems::IRON_PICKAXE() : VanillaItems::IRON_AXE(),
			ToolTier::IRON, ToolTier::GOLD => $pickaxe ? VanillaItems::STONE_PICKAXE() : VanillaItems::STONE_AXE(),
			default => $pickaxe ? VanillaItems::WOODEN_PICKAXE() : VanillaItems::WOODEN_AXE(),
		};
	}

	private function spawnTNT(Player $player, Arena $arena, int $x, int $y, int $z): void {
		$location = new Location($x + 0.5, $y, $z + 0.5, $arena->getWorld(), 0.0, 0.0);
		$tnt = new PrimedTNT($location);
		$tnt->setFuse(80);
		$tnt->spawnToAll();

		$this->tntOwners[$tnt->getId()] = $player;
	}

	private function spawnMinion(Player $player, Arena $arena, string $class, string $langKey): bool {
		$team = $arena->getTeamByPlayer($player);
		if ($team === null) {
			return false;
		}

		$direction = $player->getDirectionVector();
		$direction->y = 0.0;
		if ($direction->lengthSquared() > 0.0001) {
			$direction = $direction->normalize()->multiply(1.5);
		}

		$location = Location::fromObject(
			$player->getPosition()->addVector($direction),
			$player->getWorld(),
			$player->getLocation()->getYaw(),
			0.0
		);

		/** @var TeamMinion $minion */
		$minion = new $class($location);
		$minion->setOwner($arena, $team);
		$minion->spawnToAll();

		$arena->broadcast($this->plugin->getLang()->message($langKey, [
			"player" => $player->getName(),
			"team" => $team->getDisplayName(),
		]));

		return true;
	}

	private function launchFireball(Player $player): bool {
		$uuid = $player->getUniqueId()->toString();
		$now = microtime(true);
		if ($now - ($this->fireballCooldowns[$uuid] ?? 0.0) < self::FIREBALL_COOLDOWN) {
			return false;
		}

		$this->fireballCooldowns[$uuid] = $now;

		$direction = $player->getDirectionVector()->normalize();
		$location = Location::fromObject(
			$player->getEyePos()->addVector($direction->multiply(1.5)),
			$player->getWorld(),
			$player->getLocation()->getYaw(),
			$player->getLocation()->getPitch()
		);

		$fireball = new Snowball($location, $player);
		$fireball->setGravity(0.0);
		$fireball->setInvisible(true);
		$fireball->setMotion($direction->multiply($this->plugin->getFireballSpeed()));
		$fireball->spawnToAll();

		$this->fireballs[$fireball->getId()] = true;

		$handler = null;
		$ticks = 0;
		$handler = $this->plugin->getScheduler()->scheduleRepeatingTask(new ClosureTask(function () use ($fireball, &$handler, &$ticks): void {
			$ticks++;

			if ($handler === null || $ticks > 200 || $fireball->isClosed() || $fireball->isFlaggedForDespawn()) {
				$handler?->cancel();
				return;
			}

			$world = $fireball->getWorld();
			if (!$world->isLoaded()) {
				$handler->cancel();
				return;
			}

			$base = $fireball->getPosition();
			for ($i = 0; $i < 6; $i++) {
				$world->addParticle($base->add(
					(lcg_value() - 0.5) * 0.35,
					(lcg_value() - 0.5) * 0.35,
					(lcg_value() - 0.5) * 0.35
				), new FlameParticle());
			}
		}), 1);

		return true;
	}

	private function launchBridgeEgg(Player $player, Arena $arena): void {
		$team = $arena->getTeamByPlayer($player);
		if ($team === null) {
			return;
		}

		$location = Location::fromObject($player->getEyePos(), $player->getWorld(), $player->getLocation()->getYaw(), $player->getLocation()->getPitch());
		$egg = new Egg($location, $player);
		$egg->setGravity(0.0);
		$egg->setMotion($player->getDirectionVector()->multiply(1.2));
		$egg->spawnToAll();

		$block = VanillaBlocks::WOOL()->setColor($team->getColor());
		$placed = 0;
		$last = $egg->getPosition();
		$handler = null;

		$handler = $this->plugin->getScheduler()->scheduleRepeatingTask(new ClosureTask(function () use ($egg, $arena, $block, &$placed, &$last, &$handler): void {
			if ($handler === null || $egg->isClosed() || $egg->isFlaggedForDespawn() || $placed >= 144) {
				$handler?->cancel();

				return;
			}

			$world = $egg->getWorld();
			if (!$world->isLoaded()) {
				$handler->cancel();

				return;
			}

			$current = $egg->getPosition();

			// One block to the side of the flight direction, so the bridge is two blocks wide.
			$dx = $current->getX() - $last->getX();
			$dz = $current->getZ() - $last->getZ();
			$length = sqrt($dx * $dx + $dz * $dz);
			$sideX = 0;
			$sideZ = 0;
			if ($length > 0.001) {
				$sideX = (int) round(-$dz / $length);
				$sideZ = (int) round($dx / $length);
			}

			$steps = max(1, (int) ceil($current->distance($last) * 2.0));

			for ($i = 1; $i <= $steps; $i++) {
				$ratio = $i / $steps;
				$x = (int) floor($last->getX() + ($current->getX() - $last->getX()) * $ratio);
				$y = (int) floor($last->getY() + ($current->getY() - $last->getY()) * $ratio) - 1;
				$z = (int) floor($last->getZ() + ($current->getZ() - $last->getZ()) * $ratio);

				foreach ([[$x - $sideX, $z - $sideZ], [$x, $z], [$x + $sideX, $z + $sideZ]] as [$bx, $bz]) {
					if ($placed >= 144) {
						break;
					}

					if ($world->getBlockAt($bx, $y, $bz)->getTypeId() !== VanillaBlocks::AIR()->getTypeId()) {
						continue;
					}

					$world->setBlockAt($bx, $y, $bz, $block);
					$arena->addPlacedBlock(new Vector3($bx, $y, $bz));
					$placed++;
				}

				if ($placed >= 144) {
					break;
				}
			}

			$last = $current;
		}), 1);
	}

	private function explodeFireball(Projectile $projectile): void {
		$id = $projectile->getId();
		if (!isset($this->fireballs[$id])) {
			return;
		}

		unset($this->fireballs[$id]);

		$position = Position::fromObject($projectile->getPosition(), $projectile->getWorld());
		$owner = $projectile->getOwningEntity();
		if (!$projectile->isClosed() && !$projectile->isFlaggedForDespawn()) {
			$projectile->flagForDespawn();
		}

		$explosion = new Explosion($position, self::FIREBALL_RADIUS, $owner);
		$explosion->explodeA();
		$explosion->explodeB();

		$position->getWorld()->addParticle($position->add(0.0, 0.5, 0.0), new HugeExplodeParticle());

		$knockback = $this->plugin->getKnockback("fireball", 0.55, 1.40);
		$this->applyExplosionKnockback($position, self::FIREBALL_RADIUS, $knockback["horizontal"], $knockback["vertical"]);
	}

	/**
	 * Launches every player around an explosion. The reference plugin lets the engine handle this,
	 * but PocketMine's built-in explosion push is far too weak for BedWars, so the launch is set
	 * here and can be tuned in config.yml under "knockback".
	 */
	private function applyExplosionKnockback(Position $center, float $radius, float $horizontal, float $vertical): void {
		$world = $center->getWorld();
		if (!$world->isLoaded() || $radius <= 0.0) {
			return;
		}

		$box = new AxisAlignedBB(
			$center->x - $radius, $center->y - $radius, $center->z - $radius,
			$center->x + $radius, $center->y + $radius, $center->z + $radius
		);

		foreach ($world->getNearbyEntities($box) as $entity) {
			if (!$entity instanceof Player || !$entity->isAlive()) {
				continue;
			}

			$distance = $entity->getPosition()->distance($center);
			if ($distance > $radius) {
				continue;
			}

			$force = 1.0 - ($distance / $radius);
			$direction = $entity->getPosition()->subtractVector($center);

			if ($direction->lengthSquared() < 0.0001) {
				$direction = new Vector3(0.0, 1.0, 0.0);
			} else {
				$direction = $direction->normalize();
			}

			$motion = $direction->multiply($horizontal * $force);
			$motion->y = $vertical * (0.55 + 0.45 * $force);

			$entity->setMotion($motion);
		}
	}

	private function consumeItem(Player $player): void {
		$item = $player->getInventory()->getItemInHand();
		$item->setCount($item->getCount() - 1);
		$player->getInventory()->setItemInHand($item);
	}
}
