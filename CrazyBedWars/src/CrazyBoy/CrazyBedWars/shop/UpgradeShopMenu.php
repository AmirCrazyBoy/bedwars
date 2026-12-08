<?php

declare(strict_types=1);

namespace CrazyBoy\CrazyBedWars\shop;

use CrazyBoy\CrazyBedWars\arena\Arena;
use CrazyBoy\CrazyBedWars\arena\Team;
use CrazyBoy\CrazyBedWars\CrazyBedWars;
use muqsit\invmenu\InvMenu;
use muqsit\invmenu\transaction\InvMenuTransaction;
use muqsit\invmenu\transaction\InvMenuTransactionResult;
use pocketmine\block\VanillaBlocks;
use pocketmine\item\Item;
use pocketmine\item\VanillaItems;
use pocketmine\player\Player;

class UpgradeShopMenu {

	private const SLOTS = [
		10 => "sharpness",
		11 => "protection",
		12 => "haste",
		13 => "forge",
		14 => "heal-pool",
		15 => "trap",
	];

	private const MAX_LEVEL = [
		"sharpness" => 1,
		"protection" => 4,
		"haste" => 2,
		"forge" => 4,
		"heal-pool" => 1,
		"trap" => 1,
	];

	private const COSTS = [
		"sharpness" => [2],
		"protection" => [2, 4, 6, 8],
		"haste" => [2, 4],
		"forge" => [2, 4, 6, 8],
		"heal-pool" => [3],
		"trap" => [2],
	];

	private const CLOSE_SLOT = 22;

	private CrazyBedWars $plugin;

	public function __construct(CrazyBedWars $plugin) {
		$this->plugin = $plugin;
	}

	public function open(Player $player, Arena $arena, Team $team): void {
		$lang = $this->plugin->getLang();
		$menu = InvMenu::create(InvMenu::TYPE_CHEST);
		$menu->setName($lang->get("shop.upgrade.title"));

		$inventory = $menu->getInventory();
		$filler = VanillaBlocks::GLASS()->asItem()->setCustomName(" ");
		for ($slot = 0; $slot < 27; $slot++) {
			$inventory->setItem($slot, $filler);
		}

		foreach (self::SLOTS as $slot => $key) {
			$inventory->setItem($slot, $this->renderUpgrade($key, $arena, $team));
		}

		$inventory->setItem(self::CLOSE_SLOT, VanillaBlocks::BARRIER()->asItem()->setCustomName($lang->get("shop.upgrade.close")));

		$menu->setListener(function (InvMenuTransaction $transaction) use ($arena, $team): InvMenuTransactionResult {
			$player = $transaction->getPlayer();
			$slot = $transaction->getAction()->getSlot();

			if ($slot === self::CLOSE_SLOT) {
				$player->removeCurrentWindow();
			} elseif (isset(self::SLOTS[$slot])) {
				$this->purchase($player, $arena, $team, self::SLOTS[$slot]);
			}

			return $transaction->discard();
		});

		$menu->send($player);
	}

	public function getSlots(): array {
		return self::SLOTS;
	}

	private function renderUpgrade(string $key, Arena $arena, Team $team): Item {
		$lang = $this->plugin->getLang();
		$item = $this->icon($key);
		$level = $this->levelOf($key, $team);
		$max = self::MAX_LEVEL[$key];

		$lore = [$lang->get("shop.upgrade.level", ["level" => $level, "max" => $max])];
		$lore[] = $level >= $max
			? $lang->get("shop.upgrade.maxed")
			: $lang->get("shop.upgrade.cost", ["cost" => $this->costFor($key, $level, $arena)]);

		return $item
			->setCustomName($lang->get("shop.upgrade." . $key))
			->setLore($lore);
	}

	private function icon(string $key): Item {
		return match ($key) {
			"sharpness" => VanillaItems::IRON_SWORD(),
			"protection" => VanillaItems::IRON_CHESTPLATE(),
			"haste" => VanillaItems::GOLDEN_PICKAXE(),
			"forge" => VanillaItems::IRON_INGOT()->setCount(4),
			"heal-pool" => VanillaItems::GOLDEN_APPLE(),
			default => VanillaBlocks::TNT()->asItem(),
		};
	}

	private function levelOf(string $key, Team $team): int {
		return $key === "trap" ? ($team->isTrapArmed() ? 1 : 0) : $team->getUpgrade($key);
	}

	private function costFor(string $key, int $level, Arena $arena): int {
		$costs = self::COSTS[$key];
		$base = $costs[$level] ?? ($costs[count($costs) - 1] ?? 0);

		return $base * $arena->getMode()->getUpgradeMultiplier();
	}

	private function purchase(Player $player, Arena $arena, Team $team, string $key): void {
		$lang = $this->plugin->getLang();
		$level = $this->levelOf($key, $team);
		if ($level >= self::MAX_LEVEL[$key]) {
			return;
		}

		$cost = $this->costFor($key, $level, $arena);
		if ($this->countDiamonds($player) < $cost) {
			$player->sendMessage($lang->message("shop.upgrade.cannot-afford", ["cost" => $cost]));
			return;
		}

		$this->takeDiamonds($player, $cost);

		if ($key === "trap") {
			$team->setTrapArmed(true);
			$team->setTrapUntil(0);
		} else {
			$team->setUpgrade($key, $level + 1);
		}

		$arena->applyUpgrades($player, $team);
		$player->sendMessage($lang->message("shop.upgrade.bought"));
		$this->open($player, $arena, $team);
	}

	private function countDiamonds(Player $player): int {
		$typeId = VanillaItems::DIAMOND()->getTypeId();
		$count = 0;

		foreach ($player->getInventory()->getContents() as $item) {
			if ($item->getTypeId() === $typeId) {
				$count += $item->getCount();
			}
		}

		return $count;
	}

	private function takeDiamonds(Player $player, int $amount): void {
		$inventory = $player->getInventory();
		$typeId = VanillaItems::DIAMOND()->getTypeId();
		$remaining = $amount;

		foreach ($inventory->getContents() as $slot => $item) {
			if ($remaining <= 0) {
				return;
			}
			if ($item->getTypeId() !== $typeId) {
				continue;
			}

			$take = min($remaining, $item->getCount());
			$left = $item->getCount() - $take;
			$inventory->setItem($slot, $left > 0 ? $item->setCount($left) : VanillaItems::AIR());
			$remaining -= $take;
		}
	}
}
