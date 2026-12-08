<?php

declare(strict_types=1);

namespace CrazyBoy\CrazyBedWars\arena;

use CrazyBoy\CrazyBedWars\CrazyBedWars;
use pocketmine\entity\object\ItemEntity;
use pocketmine\item\Item;
use pocketmine\item\VanillaItems;
use pocketmine\world\particle\FloatingTextParticle;
use pocketmine\world\Position;
use pocketmine\world\World;

class Generator {

	public const TYPE_IRON = "iron";
	public const TYPE_GOLD = "gold";
	public const TYPE_DIAMOND = "diamond";
	public const TYPE_EMERALD = "emerald";

	public const IRON_INTERVAL = 25;
	/** One gold per four iron: 4 * IRON_INTERVAL. */
	public const GOLD_INTERVAL = self::IRON_INTERVAL * 4;
	public const DIAMOND_INTERVAL = 600;
	public const EMERALD_INTERVAL = 1200;

	private const TYPES = [self::TYPE_IRON, self::TYPE_GOLD, self::TYPE_DIAMOND, self::TYPE_EMERALD];

	private const TIER_FACTOR = [1 => 1.0, 2 => 0.75, 3 => 0.5];

	private string $type;
	private Position $position;
	private int $baseInterval;
	private int $amount;
	private int $maxDrops;
	private int $tier = 1;
	private ?Team $team = null;

	private int $ticks = 0;
	private array $drops = [];
	private ?FloatingTextParticle $particle = null;

	public function __construct(string $type, Position $position, int $baseInterval, int $amount = 1, int $maxDrops = 32) {
		$this->type = $type;
		$this->position = $position;
		$this->baseInterval = max(1, $baseInterval);
		$this->amount = max(1, $amount);
		$this->maxDrops = max(1, $maxDrops);
	}

	public static function fromArray(array $data, World $world): ?self {
		$type = (string) ($data["type"] ?? "");
		if (!in_array($type, self::TYPES, true)) {
			return null;
		}

		$x = $data["x"] ?? null;
		$y = $data["y"] ?? null;
		$z = $data["z"] ?? null;
		if (!is_numeric($x) || !is_numeric($y) || !is_numeric($z)) {
			return null;
		}

		$generator = new self(
			$type,
			new Position((float) $x, (float) $y, (float) $z, $world),
			(int) ($data["interval"] ?? 20),
			(int) ($data["amount"] ?? 1)
		);
		$generator->setTier((int) ($data["tier"] ?? 1));

		return $generator;
	}

	public function toArray(): array {
		return [
			"type" => $this->type,
			"x" => $this->position->getFloorX(),
			"y" => $this->position->getFloorY(),
			"z" => $this->position->getFloorZ(),
			"interval" => $this->baseInterval,
			"amount" => $this->amount,
			"tier" => $this->tier,
			"team" => $this->team?->getKey(),
		];
	}

	public function getType(): string {
		return $this->type;
	}

	public function setPosition(Position $position): void {
		$this->position = $position;
	}

	public function getPosition(): Position {
		return $this->position;
	}

	public function getInterval(): int {
		return max(1, (int) round($this->baseInterval * (self::TIER_FACTOR[$this->tier] ?? 1.0)));
	}

	public function getRemainingTicks(): int {
		return max(0, $this->getInterval() - $this->ticks);
	}

	public function getRemainingSeconds(): int {
		return (int) ceil($this->getRemainingTicks() / 20);
	}

	public function getAmount(): int {
		return $this->amount;
	}

	public function getMaxDrops(): int {
		return $this->maxDrops;
	}

	public function getTier(): int {
		return $this->tier;
	}

	public function setTier(int $tier): void {
		$this->tier = max(1, min(3, $tier));
	}

	public function getTeam(): ?Team {
		return $this->team;
	}

	public function setTeam(?Team $team): void {
		$this->team = $team;
	}

	public function isTiered(): bool {
		return $this->type === self::TYPE_DIAMOND || $this->type === self::TYPE_EMERALD;
	}

	public function isBaseGenerator(): bool {
		return $this->type === self::TYPE_IRON || $this->type === self::TYPE_GOLD;
	}

	public function getItem(): Item {
		return match ($this->type) {
			self::TYPE_IRON => VanillaItems::IRON_INGOT(),
			self::TYPE_GOLD => VanillaItems::GOLD_INGOT(),
			self::TYPE_DIAMOND => VanillaItems::DIAMOND(),
			default => VanillaItems::EMERALD(),
		};
	}

	public function getSpawnAmount(): int {
		$shares = max(1, $this->team?->count() ?? 1);
		$forge = $this->team?->getUpgrade("forge") ?? 0;

		return ($this->amount + $forge) * $shares;
	}

	public function tick(): void {
		$this->drops = array_values(array_filter($this->drops, static fn(ItemEntity $drop): bool => !$drop->isClosed() && !$drop->isFlaggedForDespawn()));

		if (++$this->ticks < $this->getInterval()) {
			return;
		}

		$this->ticks = 0;
		$this->spawn();
	}

	public function spawn(): void {
		if ($this->team !== null && $this->team->count() === 0) {
			return;
		}

		$world = $this->position->getWorld();
		if (!$world->isLoaded() || count($this->drops) >= $this->maxDrops) {
			return;
		}

		$position = $this->position->add(0.5, 0.4, 0.5);
		for ($i = 0; $i < $this->getSpawnAmount(); $i++) {
			$drop = $world->dropItem($position, $this->getItem());
			if ($drop !== null) {
				$this->drops[] = $drop;
			}
		}

		$this->updateParticle();
	}

	public function reset(): void {
		foreach ($this->drops as $drop) {
			if ($drop->isClosed() || $drop->isFlaggedForDespawn()) {
				continue;
			}

			$drop->flagForDespawn();
		}

		$this->drops = [];
		$this->ticks = 0;
		$this->particle = null;
	}

	public function updateParticle(): void {
		if (!$this->isTiered()) {
			return;
		}

		$world = $this->position->getWorld();
		if (!$world->isLoaded()) {
			return;
		}

		$text = $this->particleText();
		if ($this->particle === null) {
			$this->particle = new FloatingTextParticle($text);
		} else {
			$this->particle->setText($text);
		}

		$world->addParticle($this->position->add(0.5, 1.4, 0.5), $this->particle);
	}

	private function particleText(): string {
		return CrazyBedWars::getInstance()->getLang()->get("generator." . $this->type, [
			"tier" => $this->tier,
			"time" => (int) round($this->getInterval() / 20),
		]);
	}
}
