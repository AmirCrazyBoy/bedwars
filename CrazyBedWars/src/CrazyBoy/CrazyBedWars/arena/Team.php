<?php

declare(strict_types=1);

namespace CrazyBoy\CrazyBedWars\arena;

use CrazyBoy\CrazyBedWars\CrazyBedWars;
use pocketmine\block\utils\DyeColor;
use pocketmine\entity\Location;
use pocketmine\player\Player;
use pocketmine\world\Position;

class Team {

	private const COLORS = [
		"red" => DyeColor::RED,
		"blue" => DyeColor::BLUE,
		"green" => DyeColor::GREEN,
		"yellow" => DyeColor::YELLOW,
		"aqua" => DyeColor::CYAN,
		"white" => DyeColor::WHITE,
		"pink" => DyeColor::PINK,
		"gray" => DyeColor::GRAY,
	];

	private string $key;
	private int $maxPlayers;

	private ?Location $spawn = null;
	private ?Position $bed = null;
	private ?Location $shop = null;
	private ?Location $upgradeShop = null;
	private bool $bedAlive = true;
	private bool $eliminated = false;

	private array $upgrades = [];
	private bool $trapArmed = false;
	private int $trapUntil = 0;

	private array $players = [];

	public function __construct(string $key, int $maxPlayers) {
		$this->key = $key;
		$this->maxPlayers = $maxPlayers;
	}

	public function getKey(): string {
		return $this->key;
	}

	public function getName(): string {
		return $this->key;
	}

	public function getDisplayName(): string {
		return CrazyBedWars::getInstance()->getLang()->get("team." . $this->key);
	}

	public function getColor(): DyeColor {
		return self::COLORS[$this->key] ?? DyeColor::WHITE;
	}

	public function getMaxPlayers(): int {
		return $this->maxPlayers;
	}

	public function getSpawn(): ?Location {
		return $this->spawn;
	}

	public function setSpawn(?Location $spawn): void {
		$this->spawn = $spawn;
	}

	public function getBed(): ?Position {
		return $this->bed;
	}

	public function setBed(?Position $bed): void {
		$this->bed = $bed;
	}

	public function isBedAlive(): bool {
		return $this->bedAlive;
	}

	public function setBedAlive(bool $bedAlive): void {
		$this->bedAlive = $bedAlive;
	}

	public function isEliminated(): bool {
		return $this->eliminated;
	}

	public function setEliminated(bool $eliminated): void {
		$this->eliminated = $eliminated;
	}

	public function isConfigured(): bool {
		return $this->spawn !== null && $this->bed !== null;
	}

	public function getShop(): ?Location {
		return $this->shop;
	}

	public function setShop(?Location $shop): void {
		$this->shop = $shop;
	}

	public function getUpgradeShop(): ?Location {
		return $this->upgradeShop;
	}

	public function setUpgradeShop(?Location $upgradeShop): void {
		$this->upgradeShop = $upgradeShop;
	}

	public function getUpgrade(string $key): int {
		return $this->upgrades[$key] ?? 0;
	}

	public function setUpgrade(string $key, int $level): void {
		$this->upgrades[$key] = max(0, $level);
	}

	public function isTrapArmed(): bool {
		return $this->trapArmed;
	}

	public function setTrapArmed(bool $trapArmed): void {
		$this->trapArmed = $trapArmed;
	}

	public function getTrapUntil(): int {
		return $this->trapUntil;
	}

	public function setTrapUntil(int $trapUntil): void {
		$this->trapUntil = $trapUntil;
	}

	public function addPlayer(Player $player): void {
		$this->players[$player->getUniqueId()->toString()] = $player;
	}

	public function removePlayer(Player $player): void {
		unset($this->players[$player->getUniqueId()->toString()]);
	}

	public function hasPlayer(Player $player): bool {
		return isset($this->players[$player->getUniqueId()->toString()]);
	}

	public function getPlayers(): array {
		return array_values($this->players);
	}

	public function count(): int {
		return count($this->players);
	}

	public function isFull(): bool {
		return $this->count() >= $this->maxPlayers;
	}

	public function getFreeSlots(): int {
		return max(0, $this->maxPlayers - $this->count());
	}

	public function clear(): void {
		$this->players = [];
		$this->upgrades = [];
		$this->trapArmed = false;
		$this->trapUntil = 0;
	}
}
