<?php

declare(strict_types=1);

namespace CrazyBoy\CrazyBedWars\command;

use CrazyBoy\CrazyBedWars\arena\Arena;
use CrazyBoy\CrazyBedWars\arena\ArenaMode;
use CrazyBoy\CrazyBedWars\arena\Generator;
use CrazyBoy\CrazyBedWars\arena\WorldResetter;
use CrazyBoy\CrazyBedWars\CrazyBedWars;
use CrazyBoy\CrazyBedWars\form\ModeSelectorForm;
use CrazyBoy\CrazyBedWars\form\StatsForm;
use CrazyBoy\CrazyBedWars\shop\ShopVillager;
use pocketmine\command\Command;
use pocketmine\command\CommandExecutor;
use pocketmine\command\CommandSender;
use pocketmine\block\Chest;
use pocketmine\block\EnderChest;
use pocketmine\block\VanillaBlocks;
use pocketmine\entity\Location;
use pocketmine\entity\Villager;
use pocketmine\player\Player;
use pocketmine\math\Vector3;
use pocketmine\world\Position;

class BedWarsCommand implements CommandExecutor {

	private CrazyBedWars $plugin;

	public function __construct(CrazyBedWars $plugin) {
		$this->plugin = $plugin;
	}

	public function onCommand(CommandSender $sender, Command $command, string $label, array $args): bool {
		try {
			return $this->handle($sender, $command, $label, $args);
		} catch (\Throwable $e) {
			$this->plugin->getLogger()->error("Command /" . $label . " failed: " . $e->getMessage() . " in " . $e->getFile() . ":" . $e->getLine());

			if ($sender instanceof Player) {
				$sender->sendMessage($this->plugin->getLang()->message("general.command-error"));
			}

			return true;
		}
	}

	private function handle(CommandSender $sender, Command $command, string $label, array $args): bool {
		$lang = $this->plugin->getLang();

		if (!$sender instanceof Player) {
			$sender->sendMessage($lang->message("general.in-game-only"));
			return true;
		}

		switch (strtolower($args[0] ?? "")) {
			case "play":
				$this->play($sender, $args[1] ?? null);
				return true;
			case "leave":
				$this->plugin->getArenaManager()->leave($sender);
				return true;
			case "stats":
				(new StatsForm($this->plugin))->open($sender);
				return true;
			case "top":
				(new StatsForm($this->plugin))->openTop($sender);
				return true;
			case "create":
				$this->create($sender, $args);
				return true;
			case "setwaitinglobby":
				$this->setLobby($sender, $args);
				return true;
			case "setteamspawn":
				$this->setTeamSpawn($sender, $args);
				return true;
			case "setbed":
				$this->setBed($sender, $args);
				return true;
			case "setshop":
				$this->setShop($sender, $args, ShopVillager::TYPE_ITEM);
				return true;
			case "setupgradeshop":
				$this->setShop($sender, $args, ShopVillager::TYPE_UPGRADE);
				return true;
			case "addgen":
				$this->addGenerator($sender, $args);
				return true;
			case "savebackup":
				$this->saveBackup($sender, $args);
				return true;
			case "save":
				if ($this->guard($sender)) {
					$this->plugin->getArenaManager()->save();
					$sender->sendMessage($lang->message("command.saved"));
				}
				return true;
			case "goto":
				$this->gotoWorld($sender, $args);
				return true;
			case "debug":
				$this->debug($sender);
				return true;
			case "fixchests":
				$this->fixChests($sender, $args);
				return true;
			case "fixwindow":
				$this->fixWindow($sender, $args);
				return true;
			default:
				$sender->sendMessage($lang->get("command.usage"));
				if ($sender->hasPermission("crazybedwars.admin")) {
					$sender->sendMessage($lang->get("command.admin-usage"));
				}
				return true;
		}
	}

	private function play(Player $player, ?string $mode): void {
		if ($mode === null) {
			(new ModeSelectorForm($this->plugin))->open($player);
			return;
		}

		$arenaMode = ArenaMode::fromName($mode);
		if ($arenaMode === null) {
			$player->sendMessage($this->plugin->getLang()->message("general.unknown-mode"));
			return;
		}

		$this->plugin->getArenaManager()->joinMode($player, $arenaMode);
	}

	private function create(Player $player, array $args): void {
		if (!$this->guard($player)) {
			return;
		}

		$lang = $this->plugin->getLang();
		if (count($args) < 3) {
			$player->sendMessage($lang->get("command.admin-usage"));
			return;
		}

		$arenaMode = ArenaMode::fromName($args[2]);
		if ($arenaMode === null) {
			$player->sendMessage($lang->message("general.unknown-mode"));
			return;
		}

		$arena = $this->plugin->getArenaManager()->createArena($args[1], $arenaMode, $player->getWorld());
		if ($arena === null) {
			$player->sendMessage($lang->message("command.exists", ["arena" => $args[1]]));
			return;
		}

		$this->plugin->getArenaManager()->save();
		$player->sendMessage($lang->message("command.created", ["arena" => $arena->getName()]));
	}

	private function setLobby(Player $player, array $args): void {
		$arena = $this->findArena($player, $args);
		if ($arena === null) {
			return;
		}

		$arena->setWaitingLobby($this->locationOf($player));
		$this->plugin->getArenaManager()->save();

		$player->sendMessage($this->plugin->getLang()->message("command.lobby-set", ["arena" => $arena->getName()]));
	}

	private function setTeamSpawn(Player $player, array $args): void {
		$arena = $this->findArena($player, $args);
		if ($arena === null) {
			return;
		}

		$team = $arena->getTeam(strtolower($args[2] ?? ""));
		if ($team === null) {
			$player->sendMessage($this->plugin->getLang()->message("command.invalid-team"));
			return;
		}

		$team->setSpawn($this->locationOf($player));
		$this->plugin->getArenaManager()->save();

		$player->sendMessage($this->plugin->getLang()->message("command.spawn-set", ["team" => $team->getDisplayName()]));
	}

	private function setBed(Player $player, array $args): void {
		$arena = $this->findArena($player, $args);
		if ($arena === null) {
			return;
		}

		$team = $arena->getTeam(strtolower($args[2] ?? ""));
		if ($team === null) {
			$player->sendMessage($this->plugin->getLang()->message("command.invalid-team"));
			return;
		}

		$block = $player->getTargetBlock(6);
		$position = $block !== null
			? $block->getPosition()
			: Position::fromObject($player->getPosition(), $player->getWorld());

		$team->setBed(new Position($position->getFloorX(), $position->getFloorY(), $position->getFloorZ(), $player->getWorld()));
		$this->plugin->getArenaManager()->save();

		$player->sendMessage($this->plugin->getLang()->message("command.bed-set", ["team" => $team->getDisplayName()]));
	}

	private function setShop(Player $player, array $args, string $type): void {
		$arena = $this->findArena($player, $args);
		if ($arena === null) {
			return;
		}

		$team = $arena->getTeam(strtolower($args[2] ?? ""));
		if ($team === null) {
			$player->sendMessage($this->plugin->getLang()->message("command.invalid-team"));
			return;
		}

		$location = $this->locationOf($player);
		if ($type === ShopVillager::TYPE_UPGRADE) {
			$team->setUpgradeShop($location);
		} else {
			$team->setShop($location);
		}

		$this->plugin->getArenaManager()->save();

		$villagers = $this->plugin->getShopVillager();
		$villagers->despawn($arena, $team, $type);
		$villagers->spawn($arena, $team, $type);

		$key = $type === ShopVillager::TYPE_UPGRADE ? "command.upgrade-shop-set" : "command.shop-set";

		$player->sendMessage($this->plugin->getLang()->message($key, ["team" => $team->getDisplayName()]));
	}

	private function addGenerator(Player $player, array $args): void {
		$arena = $this->findArena($player, $args);
		if ($arena === null) {
			return;
		}

		$lang = $this->plugin->getLang();
		$type = strtolower($args[2] ?? "");
		if (!in_array($type, [Generator::TYPE_IRON, Generator::TYPE_GOLD, Generator::TYPE_DIAMOND, Generator::TYPE_EMERALD], true)) {
			$player->sendMessage($lang->message("command.gen-invalid"));
			return;
		}

		$interval = match ($type) {
			Generator::TYPE_IRON => Generator::IRON_INTERVAL,
			Generator::TYPE_GOLD => Generator::GOLD_INTERVAL,
			Generator::TYPE_DIAMOND => Generator::DIAMOND_INTERVAL,
			default => Generator::EMERALD_INTERVAL,
		};

		$generator = new Generator($type, Position::fromObject($player->getPosition(), $player->getWorld()), $interval);
		$teamKey = isset($args[3]) ? strtolower($args[3]) : null;

		if ($teamKey !== null) {
			$team = $arena->getTeam($teamKey);
			if ($team === null) {
				$player->sendMessage($lang->message("command.invalid-team"));
				return;
			}
			$generator->setTeam($team);
		} elseif ($type === Generator::TYPE_IRON || $type === Generator::TYPE_GOLD) {
			$player->sendMessage($lang->message("command.invalid-team"));
			return;
		}

		$arena->addGenerator($generator);
		$this->plugin->getArenaManager()->save();

		$player->sendMessage($lang->message("command.gen-added", ["arena" => $arena->getName()]));
	}

	private function saveBackup(Player $player, array $args): void {
		$arena = $this->findArena($player, $args);
		if ($arena === null) {
			return;
		}

		$resetter = new WorldResetter($this->plugin);
		$player->sendMessage($resetter->saveBackup($arena)
			? $this->plugin->getLang()->message("command.backup-saved", ["arena" => $arena->getName()])
			: $this->plugin->getLang()->message("command.backup-failed", ["arena" => $arena->getName()]));
	}

	private function findArena(Player $player, array $args): ?Arena {
		if (!$this->guard($player)) {
			return null;
		}

		$name = $args[1] ?? "";
		$arena = $name === "" ? null : $this->plugin->getArenaManager()->getArena($name);
		if ($arena === null) {
			$player->sendMessage($this->plugin->getLang()->message("general.arena-not-found", ["arena" => $name]));
			return null;
		}

		return $arena;
	}

	private function locationOf(Player $player): Location {
		return Location::fromObject($player->getPosition(), $player->getWorld(), $player->getLocation()->getYaw(), $player->getLocation()->getPitch());
	}

	private function gotoWorld(Player $player, array $args): void {
		if (!$this->guard($player)) {
			return;
		}

		$lang = $this->plugin->getLang();
		$name = $args[1] ?? "";
		if ($name === "") {
			$player->sendMessage($lang->get("command.goto-usage"));
			return;
		}

		$worldManager = $this->plugin->getServer()->getWorldManager();
		$world = $worldManager->getWorldByName($name);
		if ($world === null && $worldManager->isWorldGenerated($name)) {
			$worldManager->loadWorld($name);
			$world = $worldManager->getWorldByName($name);
		}

		if ($world === null) {
			$player->sendMessage($lang->message("command.world-missing", ["world" => $name]));
			return;
		}

		if (isset($args[4])) {
			$player->teleport(new Position((float) $args[2], (float) $args[3], (float) $args[4], $world));
		} else {
			$player->teleport($world->getSafeSpawn());
		}

		$player->sendMessage($lang->message("command.goto-done", ["world" => $name]));
	}

	private function fixChests(Player $player, array $args): void {
		if (!$this->guard($player)) {
			return;
		}

		$radius = max(1, min(16, (int) ($args[1] ?? 8)));
		$world = $player->getWorld();
		$center = $player->getPosition();

		$targets = [];
		$ender = [];

		for ($x = -$radius; $x <= $radius; $x++) {
			for ($y = -$radius; $y <= $radius; $y++) {
				for ($z = -$radius; $z <= $radius; $z++) {
					$position = new Vector3(
						(int) floor($center->getX()) + $x,
						(int) floor($center->getY()) + $y,
						(int) floor($center->getZ()) + $z
					);

					$block = $world->getBlock($position);
					if (!$block instanceof Chest && !$block instanceof EnderChest) {
						continue;
					}

					$targets[] = $position;
					$ender[] = $block instanceof EnderChest;
				}
			}
		}

		foreach ($targets as $position) {
			$world->setBlock($position, VanillaBlocks::AIR());
		}

		$this->plugin->getScheduler()->scheduleDelayedTask(new \pocketmine\scheduler\ClosureTask(function () use ($world, $targets, $ender): void {
			foreach ($targets as $index => $position) {
				$world->setBlock($position, ($ender[$index] ?? false) ? VanillaBlocks::ENDER_CHEST() : VanillaBlocks::CHEST());
			}
		}), 2);

		$player->sendMessage("§aRe-placed §f" . count($targets) . "§a container block(s) within §f" . $radius . "§a blocks.");
	}

	/**
	 * Resets a stuck inventory window. A container that was opened server side but never shown
	 * by the client leaves a pending window close behind, and from then on every GUI request is
	 * deferred forever. Simulating the client's close acknowledgement clears that state.
	 */
	private function fixWindow(Player $player, array $args): void {
		$lang = $this->plugin->getLang();
		$target = $player;

		if (isset($args[1])) {
			if (!$this->guard($player)) {
				return;
			}

			$target = $this->plugin->getServer()->getPlayerExact($args[1]);
			if ($target === null) {
				$player->sendMessage($lang->message("general.player-not-found", ["player" => $args[1]]));
				return;
			}
		}

		try {
			$manager = $target->getNetworkSession()->getInvManager();

			// Close whatever the server thinks is open, then acknowledge that close the same way
			// the client would. That clears the pending-close state which otherwise defers every
			// future window open forever.
			$target->removeCurrentWindow();

			if ($manager !== null) {
				$manager->onClientRemoveWindow($manager->getCurrentWindowId());
				$manager->syncAll();
			}
		} catch (\Throwable $e) {
			$this->plugin->getLogger()->warning("Could not reset the window of " . $target->getName() . ": " . $e->getMessage());
		}

		$target->sendMessage($lang->message("general.window-reset"));
	}

	private function debug(Player $player): void {
		$manager = $this->plugin->getArenaManager();
		$arena = $manager->getArenaByPlayer($player);
		$team = $arena?->getTeamByPlayer($player);
		$window = $player->getCurrentWindow();

		$villagers = 0;
		foreach ($player->getWorld()->getEntities() as $entity) {
			if ($entity instanceof Villager) {
				$villagers++;
			}
		}

		$player->sendMessage("§8--- BedWars debug ---");
		$player->sendMessage("§7world: §f" . $player->getWorld()->getFolderName());
		$player->sendMessage("§7gamemode: §f" . $player->getGamemode()->getEnglishName());
		$player->sendMessage("§7arena: §f" . ($arena?->getName() ?? "none") . " §7state: §f" . ($arena?->getState() ?? "-"));
		$player->sendMessage("§7team: §f" . ($team?->getKey() ?? "none"));
		$player->sendMessage("§7registered: §f" . ($arena !== null && $manager->getArenaByPlayer($player) === $arena ? "yes" : "no"));
		$player->sendMessage("§7window: §f" . ($window === null ? "none" : get_class($window)));
		$player->sendMessage("§7villagers in world: §f" . $villagers);
	}

	private function guard(Player $player): bool {
		if ($player->hasPermission("crazybedwars.admin")) {
			return true;
		}

		$player->sendMessage($this->plugin->getLang()->message("general.no-permission"));

		return false;
	}
}
