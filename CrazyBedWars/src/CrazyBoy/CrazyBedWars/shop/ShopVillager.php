<?php

declare(strict_types=1);

namespace CrazyBoy\CrazyBedWars\shop;

use CrazyBoy\CrazyBedWars\arena\Arena;
use CrazyBoy\CrazyBedWars\arena\Team;
use CrazyBoy\CrazyBedWars\CrazyBedWars;
use pocketmine\entity\Entity;
use pocketmine\entity\Location;
use pocketmine\entity\Villager;
use pocketmine\player\Player;
use pocketmine\world\World;

class ShopVillager {

	public const TYPE_ITEM = "item";
	public const TYPE_UPGRADE = "upgrade";

	public const TYPES = [self::TYPE_ITEM, self::TYPE_UPGRADE];

	private CrazyBedWars $plugin;

	private array $spawned = [];
	private array $owners = [];

	private ?\Closure $itemShop = null;
	private ?\Closure $upgradeShop = null;

	public function __construct(CrazyBedWars $plugin) {
		$this->plugin = $plugin;
	}

	public function setItemShopHandler(?\Closure $itemShop): void {
		$this->itemShop = $itemShop;
	}

	public function setUpgradeShopHandler(?\Closure $upgradeShop): void {
		$this->upgradeShop = $upgradeShop;
	}

	public function spawnAll(): void {
		foreach ($this->plugin->getArenaManager()->getArenas() as $arena) {
			$this->spawnArena($arena);
		}
	}

	public function spawnArena(Arena $arena): void {
		foreach ($arena->getTeams() as $team) {
			foreach (self::TYPES as $type) {
				$this->spawn($arena, $team, $type);
			}
		}

		$this->purgeStrays($arena->getWorld());
	}

	public function purgeStrays(World $world): int {
		if (!$world->isLoaded()) {
			return 0;
		}

		$removed = 0;
		$names = [
			$this->plugin->getLang()->get("shop.villager-item"),
			$this->plugin->getLang()->get("shop.villager-upgrade"),
		];

		foreach ($world->getEntities() as $entity) {
			if (!$entity instanceof Villager || isset($this->owners[$entity->getId()])) {
				continue;
			}
			if (!in_array($entity->getNameTag(), $names, true)) {
				continue;
			}
			if ($entity->isClosed() || $entity->isFlaggedForDespawn()) {
				continue;
			}

			$entity->flagForDespawn();
			$removed++;
		}

		if ($removed > 0) {
			$this->plugin->getLogger()->info("Removed " . $removed . " stray villager(s) from world " . $world->getFolderName());
		}

		return $removed;
	}

	public function spawn(Arena $arena, Team $team, string $type = self::TYPE_ITEM): void {
		$shop = $this->locationOf($team, $type);
		if ($shop === null) {
			return;
		}

		$world = $shop->getWorld();
		if (!$world->isLoaded()) {
			return;
		}

		$key = $this->keyOf($arena, $team, $type);
		$existing = $this->spawned[$key] ?? null;
		if ($existing !== null) {
			if (!$existing->isClosed() && $existing->getWorld() === $world) {
				return;
			}

			unset($this->owners[$existing->getId()], $this->spawned[$key]);
			if (!$existing->isClosed() && !$existing->isFlaggedForDespawn()) {
				$existing->flagForDespawn();
			}
		}

		$location = Location::fromObject($shop, $world, 180.0, 0.0);
		$villager = new Villager($location);
		$villager->setCanSaveWithChunk(false);
		$villager->setNameTag($this->plugin->getLang()->get("shop.villager-" . $type));
		$villager->setNameTagVisible(true);
		$villager->setNameTagAlwaysVisible(true);
		$villager->setGravity(0.0);
		$villager->spawnToAll();

		$this->spawned[$key] = $villager;
		$this->owners[$villager->getId()] = [$arena, $team, $type];
	}

	public function despawn(Arena $arena, Team $team, string $type): void {
		$key = $this->keyOf($arena, $team, $type);
		$existing = $this->spawned[$key] ?? null;
		if ($existing === null) {
			return;
		}

		unset($this->owners[$existing->getId()], $this->spawned[$key]);

		if (!$existing->isClosed() && !$existing->isFlaggedForDespawn()) {
			$existing->flagForDespawn();
		}
	}

	public function despawnAll(): void {
		foreach ($this->spawned as $villager) {
			if ($villager->isClosed() || $villager->isFlaggedForDespawn()) {
				continue;
			}

			$villager->flagForDespawn();
		}

		$this->spawned = [];
		$this->owners = [];
	}

	public function isShopVillager(Entity $entity): bool {
		if (!isset($this->owners[$entity->getId()])) {
			return false;
		}

		return !$entity->isClosed();
	}

	public function handleInteract(Player $player, Entity $entity): void {
		$entry = $this->owners[$entity->getId()] ?? null;
		if ($entry === null) {
			$this->reject($player, "not a registered shop villager (id " . $entity->getId() . ")");

			return;
		}

		$arena = $entry[0];
		$type = $entry[2];

		if ($this->plugin->getArenaManager()->getArenaByPlayer($player) !== $arena) {
			$this->reject($player, "player is not inside arena " . $arena->getName());

			return;
		}
		if ($arena->getState() !== Arena::STATE_IN_GAME) {
			$this->reject($player, "arena state is " . $arena->getState());

			return;
		}

		if ($arena->isSpectator($player)) {
			$this->reject($player, "player is spectating");

			return;
		}

		$team = $arena->getTeamByPlayer($player);
		if ($team === null) {
			$this->reject($player, "player has no team");

			return;
		}

		$handler = $type === self::TYPE_UPGRADE ? $this->upgradeShop : $this->itemShop;
		if ($handler === null) {
			$this->reject($player, "no handler for " . $type);

			return;
		}

		$handler($player, $arena, $team);
	}

	private function reject(Player $player, string $reason): void {
		$this->plugin->getLogger()->info("Shop interaction rejected for " . $player->getName() . ": " . $reason);
	}

	public function getMissingUpgradeShops(Arena $arena): array {
		$missing = [];
		foreach ($arena->getTeams() as $key => $team) {
			if ($team->getShop() !== null && $team->getUpgradeShop() === null) {
				$missing[] = $key;
			}
		}

		return $missing;
	}

	private function locationOf(Team $team, string $type): ?Location {
		return $type === self::TYPE_UPGRADE ? $team->getUpgradeShop() : $team->getShop();
	}

	private function keyOf(Arena $arena, Team $team, string $type): string {
		return $arena->getName() . "|" . $team->getKey() . "|" . $type;
	}
}
