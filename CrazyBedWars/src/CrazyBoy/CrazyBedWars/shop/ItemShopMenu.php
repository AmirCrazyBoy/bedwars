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
use pocketmine\block\utils\MobHeadType;
use pocketmine\inventory\PlayerInventory;
use pocketmine\item\Armor;
use pocketmine\item\Axe;
use pocketmine\item\enchantment\EnchantmentInstance;
use pocketmine\item\enchantment\VanillaEnchantments;
use pocketmine\item\Item;
use pocketmine\item\Pickaxe;
use pocketmine\item\PotionType;
use pocketmine\item\Shears;
use pocketmine\item\Sword;
use pocketmine\item\ToolTier;
use pocketmine\item\VanillaItems;
use pocketmine\player\Player;

class ItemShopMenu {

	private const CATEGORIES = ["all", "blocks", "weapons", "armor", "tools", "bows", "potions", "specials"];

	private const ITEM_ROW_START = 2;
	private const ITEM_ROWS = 4;
	private const ITEM_COLUMNS = 7;
	private const ITEM_COLUMN_OFFSET = 1;

	private CrazyBedWars $plugin;

	public function __construct(CrazyBedWars $plugin) {
		$this->plugin = $plugin;
	}

	public function open(Player $player, Arena $arena, Team $team): void {
		$this->openCategory($player, $arena, $team, self::CATEGORIES[0]);
	}

	public function getCategories(): array {
		return self::CATEGORIES;
	}

	private function openCategory(Player $player, Arena $arena, Team $team, string $category): void {
		$lang = $this->plugin->getLang();
		$menu = InvMenu::create(InvMenu::TYPE_DOUBLE_CHEST);
		$menu->setName($lang->get("shop.item.title"));

		$inventory = $menu->getInventory();
		foreach (self::CATEGORIES as $index => $key) {
			$inventory->setItem($index, $this->tabItem($key, $key === $category));
		}

		$slots = $this->itemSlots();
		$entries = $this->entries($category, $team);

		$map = [];
		foreach ($entries as $index => $entry) {
			if (!isset($slots[$index])) {
				break;
			}

			$slot = $slots[$index];
			$inventory->setItem($slot, $this->renderItem($entry, $player));
			$map[$slot] = $index;
		}

		$menu->setListener(function (InvMenuTransaction $transaction) use ($arena, $team, $category, $map): InvMenuTransactionResult {
			$player = $transaction->getPlayer();
			$slot = $transaction->getAction()->getSlot();

			if ($slot >= 0 && $slot < count(self::CATEGORIES)) {
				$target = self::CATEGORIES[$slot];
				if ($target !== $category) {
					$this->openCategory($player, $arena, $team, $target);
				}
			} elseif (isset($map[$slot])) {
				$entry = $this->entries($category, $team)[$map[$slot]] ?? null;
				if ($entry !== null) {
					$this->purchase($player, $arena, $team, $entry);
				}
			}

			return $transaction->discard();
		});

		$menu->send($player);
	}

	private function itemSlots(): array {
		$slots = [];
		for ($row = 0; $row < self::ITEM_ROWS; $row++) {
			$base = (self::ITEM_ROW_START + $row) * 9;

			for ($column = 0; $column < self::ITEM_COLUMNS; $column++) {
				$slots[] = $base + self::ITEM_COLUMN_OFFSET + $column;
			}
		}

		return $slots;
	}

	private function entries(string $category, Team $team): array {
		$groups = [
			"blocks" => [
				$this->entry("wool", VanillaBlocks::WOOL()->setColor($team->getColor())->asItem()->setCount(16), 4, "iron"),
				$this->entry("concrete", VanillaBlocks::CONCRETE()->setColor($team->getColor())->asItem()->setCount(16), 12, "iron"),
				$this->entry("end-stone", VanillaBlocks::END_STONE()->asItem()->setCount(12), 24, "iron"),
				$this->entry("glass", VanillaBlocks::GLASS()->asItem()->setCount(16), 12, "iron"),
				$this->entry("obsidian", VanillaBlocks::OBSIDIAN()->asItem()->setCount(4), 4, "emerald"),
			],
			"weapons" => [
				$this->entry("stone-sword", VanillaItems::STONE_SWORD(), 10, "iron", "item", [], 2, "sword"),
				$this->entry("iron-sword", VanillaItems::IRON_SWORD(), 7, "gold", "item", [], 3, "sword"),
				$this->entry("diamond-sword", VanillaItems::DIAMOND_SWORD(), 4, "emerald", "item", [], 4, "sword"),
				$this->entry("knockback-stick", $this->knockbackStick(), 5, "gold", "item", [], 1, "unique"),
			],
			"armor" => [
				// Only leggings and boots are replaced: helmet and chestplate stay team leather.
				$this->entry("chainmail", VanillaItems::CHAINMAIL_CHESTPLATE(), 40, "iron", "armor", [
					VanillaItems::CHAINMAIL_LEGGINGS(),
					VanillaItems::CHAINMAIL_BOOTS(),
				], 1, "armor"),
				$this->entry("iron-armor", VanillaItems::IRON_CHESTPLATE(), 12, "gold", "armor", [
					VanillaItems::IRON_LEGGINGS(),
					VanillaItems::IRON_BOOTS(),
				], 2, "armor"),
				$this->entry("diamond-armor", VanillaItems::DIAMOND_CHESTPLATE(), 6, "emerald", "armor", [
					VanillaItems::DIAMOND_LEGGINGS(),
					VanillaItems::DIAMOND_BOOTS(),
				], 3, "armor"),
			],
			"tools" => [
				$this->entry("iron-pickaxe", VanillaItems::IRON_PICKAXE(), 10, "iron", "tool", [], 3, "pickaxe"),
				$this->entry("diamond-pickaxe", VanillaItems::DIAMOND_PICKAXE(), 3, "gold", "tool", [], 4, "pickaxe"),
				$this->entry("iron-axe", VanillaItems::IRON_AXE(), 10, "iron", "tool", [], 3, "axe"),
				$this->entry("diamond-axe", VanillaItems::DIAMOND_AXE(), 3, "gold", "tool", [], 4, "axe"),
				$this->entry("shears", VanillaItems::SHEARS(), 20, "iron", "item", [], 1, "unique"),
			],
			"bows" => [
				$this->entry("bow", VanillaItems::BOW(), 12, "gold"),
				$this->entry("arrows", VanillaItems::ARROW()->setCount(8), 2, "gold"),
			],
			"potions" => [
				$this->entry("speed", $this->potion("speed"), 1, "emerald", "potion"),
				$this->entry("jump", $this->potion("jump"), 1, "emerald", "potion"),
				$this->entry("invisibility", $this->potion("invisibility"), 2, "emerald", "potion"),
			],
			"specials" => [
				$this->entry("tnt", $this->tagged(VanillaBlocks::TNT()->asItem(), "bw-tnt"), 8, "gold"),
				$this->entry("fireball", $this->tagged(VanillaItems::FIRE_CHARGE(), "bw-fireball"), 40, "iron"),
				$this->entry("bridge-egg", $this->tagged(VanillaItems::EGG(), "bw-bridge-egg"), 1, "emerald"),
				$this->entry("water-bucket", VanillaItems::WATER_BUCKET(), 1, "emerald"),
				$this->entry("iron-golem", $this->tagged(VanillaBlocks::MOB_HEAD()->setMobHeadType(MobHeadType::ZOMBIE)->asItem(), "bw-golem"), 128, "iron"),
				$this->entry("silverfish", $this->tagged(VanillaBlocks::INFESTED_STONE()->asItem(), "bw-silverfish"), 40, "iron"),
				$this->entry("ender-pearl", VanillaItems::ENDER_PEARL(), 4, "emerald"),
				$this->entry("golden-apple", VanillaItems::GOLDEN_APPLE(), 3, "gold"),
			],
		];

		if ($category === "all") {
			return array_merge(
				$groups["blocks"],
				$groups["weapons"],
				$groups["tools"],
				$groups["armor"],
				$groups["bows"],
				$groups["potions"],
				$groups["specials"]
			);
		}

		return $groups[$category] ?? [];
	}

	private function entry(string $key, Item $item, int $price, string $currency, string $type = "item", array $pieces = [], int $rank = 0, ?string $family = null): array {
		return [
			"key" => $key,
			"item" => $item,
			"price" => $price,
			"currency" => $currency,
			"type" => $type,
			"pieces" => $pieces,
			"rank" => $rank,
			"family" => $family,
		];
	}

	private function purchase(Player $player, Arena $arena, Team $team, array $entry): void {
		$lang = $this->plugin->getLang();
		$inventory = $player->getInventory();
		$cost = $this->formatCost($entry["price"], $entry["currency"]);
		$item = $entry["item"];

		if ($entry["rank"] > 0 && $this->ownedRank($player, $entry) >= $entry["rank"]) {
			$player->sendMessage($lang->message("shop.item.already-owned"));
			return;
		}

		if ($this->countCurrency($inventory, $entry["currency"]) < $entry["price"]) {
			$player->sendMessage($lang->message("shop.item.cannot-afford", ["cost" => $cost]));
			return;
		}

		if ($entry["type"] === "armor") {
			$armor = $player->getArmorInventory();
			$pieces = $entry["pieces"];
			$armor->setLeggings($pieces[0]);
			$armor->setBoots($pieces[1]);
		} elseif ($entry["family"] === "sword" || $entry["type"] === "tool") {
			$replaced = false;
			foreach ($inventory->getContents() as $slot => $existing) {
				if (!$this->sameFamily($item, $existing)) {
					continue;
				}

				$inventory->setItem($slot, $item);
				$replaced = true;
				break;
			}

			if (!$replaced) {
				if (!$inventory->canAddItem($item)) {
					$player->sendMessage($lang->message("shop.item.full"));
					return;
				}
				$inventory->addItem($item);
			}
		} else {
			if (!$inventory->canAddItem($item)) {
				$player->sendMessage($lang->message("shop.item.full"));
				return;
			}
			$inventory->addItem($item);
		}

		$this->takeCurrency($inventory, $entry["currency"], $entry["price"]);
		$arena->applyUpgrades($player, $team);
		$player->sendMessage($lang->message("shop.item.bought", ["item" => $lang->get("shop.items." . $entry["key"])]));
	}

	private function sameFamily(Item $item, Item $existing): bool {
		if ($item instanceof Sword) {
			return $existing instanceof Sword;
		}

		if ($item instanceof Pickaxe) {
			return $existing instanceof Pickaxe;
		}

		if ($item instanceof Axe) {
			return $existing instanceof Axe;
		}

		return false;
	}

	private function ownedRank(Player $player, array $entry): int {
		$family = $entry["family"] ?? null;
		if ($family === null) {
			return 0;
		}

		if ($family === "armor") {
			return $this->armorRank($player);
		}

		$best = 0;
		$contents = array_merge(
			$player->getInventory()->getContents(),
			$player->getArmorInventory()->getContents(),
			$player->getOffHandInventory()->getContents()
		);

		foreach ($contents as $item) {
			if ($family === "unique") {
				if ($item->getTypeId() === $entry["item"]->getTypeId()) {
					return $entry["rank"];
				}

				if ($item instanceof Shears && $entry["item"] instanceof Shears) {
					return $entry["rank"];
				}

				continue;
			}

			if ($family === "sword" && $item instanceof Sword) {
				$best = max($best, $this->tierRank($item->getTier()));
			} elseif ($family === "pickaxe" && $item instanceof Pickaxe) {
				$best = max($best, $this->tierRank($item->getTier()));
			} elseif ($family === "axe" && $item instanceof Axe) {
				$best = max($best, $this->tierRank($item->getTier()));
			}
		}

		return $best;
	}

	private function tierRank(ToolTier $tier): int {
		return match ($tier) {
			ToolTier::WOOD => 1,
			ToolTier::STONE => 2,
			ToolTier::IRON, ToolTier::GOLD => 3,
			ToolTier::DIAMOND => 4,
			ToolTier::NETHERITE => 5,
			default => 0,
		};
	}

	private function armorRank(Player $player): int {
		// The chestplate stays team leather, so the leggings are what shows the bought tier.
		$leggings = $player->getArmorInventory()->getLeggings();
		if (!$leggings instanceof Armor) {
			return 0;
		}

		$points = $leggings->getDefensePoints();

		return match (true) {
			$points >= 6 => 3,   // diamond leggings
			$points >= 5 => 2,   // iron leggings
			$points >= 4 => 1,   // chainmail leggings
			default => 0,        // leather
		};
	}

	private function renderItem(array $entry, Player $player): Item {
		$lang = $this->plugin->getLang();
		$lore = [];

		if ($entry["rank"] > 0 && $this->ownedRank($player, $entry) >= $entry["rank"]) {
			$lore[] = $lang->get("shop.item.owned");
		} else {
			$lore[] = $lang->get("shop.item.cost", ["cost" => $this->formatCost($entry["price"], $entry["currency"])]);
		}

		return $entry["item"]
			->setCustomName($lang->get("shop.items." . $entry["key"]))
			->setLore($lore);
	}

	private function tabItem(string $category, bool $selected): Item {
		$lang = $this->plugin->getLang();
		$item = match ($category) {
			"all" => VanillaItems::NETHER_STAR(),
			"blocks" => VanillaBlocks::WOOL()->asItem(),
			"weapons" => VanillaItems::IRON_SWORD(),
			"armor" => VanillaItems::IRON_CHESTPLATE(),
			"tools" => VanillaItems::IRON_PICKAXE(),
			"bows" => VanillaItems::BOW(),
			"potions" => VanillaItems::POTION(),
			default => VanillaBlocks::TNT()->asItem(),
		};

		$name = $lang->get("shop.item." . $category);

		return $item->setCustomName($selected ? $name . "\n" . $lang->get("shop.item.selected") : $name);
	}

	private function knockbackStick(): Item {
		$item = VanillaItems::STICK();
		$item->addEnchantment(new EnchantmentInstance(VanillaEnchantments::KNOCKBACK(), 1));

		return $item;
	}

	private function potion(string $key): Item {
		$potion = VanillaItems::POTION();
		$potion->setType(match ($key) {
			"speed" => PotionType::STRONG_SWIFTNESS(),
			"jump" => PotionType::STRONG_LEAPING(),
			"invisibility" => PotionType::INVISIBILITY(),
			default => PotionType::AWKWARD(),
		});

		$tag = $potion->getNamedTag();
		$tag->setString("bw-potion", $key);
		$potion->setNamedTag($tag);

		return $potion;
	}

	private function tagged(Item $item, string $tagName): Item {
		$tag = $item->getNamedTag();
		$tag->setByte($tagName, 1);
		$item->setNamedTag($tag);

		return $item;
	}

	private function formatCost(int $amount, string $currency): string {
		return $amount . " " . $this->plugin->getLang()->get("shop.item." . $currency);
	}

	private function currencyItem(string $currency): Item {
		return match ($currency) {
			"gold" => VanillaItems::GOLD_INGOT(),
			"emerald" => VanillaItems::EMERALD(),
			default => VanillaItems::IRON_INGOT(),
		};
	}

	private function countCurrency(PlayerInventory $inventory, string $currency): int {
		$typeId = $this->currencyItem($currency)->getTypeId();
		$count = 0;

		foreach ($inventory->getContents() as $item) {
			if ($item->getTypeId() === $typeId) {
				$count += $item->getCount();
			}
		}

		return $count;
	}

	private function takeCurrency(PlayerInventory $inventory, string $currency, int $amount): void {
		$typeId = $this->currencyItem($currency)->getTypeId();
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
