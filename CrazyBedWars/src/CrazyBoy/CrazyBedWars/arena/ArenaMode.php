<?php

declare(strict_types=1);

namespace CrazyBoy\CrazyBedWars\arena;

enum ArenaMode: string {

	case SOLO = "solo";
	case DOUBLES = "doubles";
	case TRIPLES = "triples";
	case SQUADS = "squads";

	private const EIGHT_TEAMS = ["red", "blue", "green", "yellow", "aqua", "white", "pink", "gray"];
	private const FOUR_TEAMS = ["red", "blue", "green", "yellow"];

	public static function fromName(?string $name): ?self {
		if ($name === null) {
			return null;
		}

		return self::tryFrom(strtolower(trim($name)));
	}

	public function getLabelKey(): string {
		return "mode." . $this->value;
	}

	public function getTeamKeys(): array {
		return match ($this) {
			self::SOLO, self::DOUBLES => self::EIGHT_TEAMS,
			self::TRIPLES, self::SQUADS => self::FOUR_TEAMS,
		};
	}

	public function getTeamSize(): int {
		return match ($this) {
			self::SOLO => 1,
			self::DOUBLES => 2,
			self::TRIPLES => 3,
			self::SQUADS => 4,
		};
	}

	public function getTeamCount(): int {
		return count($this->getTeamKeys());
	}

	public function getMinPlayers(): int {
		return match ($this) {
			self::SOLO => 2,
			self::DOUBLES => 4,
			self::TRIPLES => 6,
			self::SQUADS => 8,
		};
	}

	public function getMaxPlayers(): int {
		return $this->getTeamCount() * $this->getTeamSize();
	}

	public function getUpgradeMultiplier(): int {
		return match ($this) {
			self::SOLO, self::DOUBLES => 1,
			self::TRIPLES, self::SQUADS => 2,
		};
	}
}
