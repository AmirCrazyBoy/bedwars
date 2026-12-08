<?php

declare(strict_types=1);

namespace CrazyBoy\CrazyBedWars\entity;

use pocketmine\entity\EntitySizeInfo;
use pocketmine\network\mcpe\protocol\types\entity\EntityIds;

class ArenaGolem extends TeamMinion {

	public static function getNetworkTypeId(): string {
		return EntityIds::IRON_GOLEM;
	}

	protected function getInitialSizeInfo(): EntitySizeInfo {
		return new EntitySizeInfo(2.9, 1.4, 2.7);
	}

	public function getName(): string {
		return "Iron Golem";
	}

	protected function getMinionHealth(): int {
		return 100;
	}

	protected function getMoveSpeed(): float {
		return 0.23;
	}

	protected function getAttackDamage(): float {
		return 7.0;
	}

	protected function getAttackInterval(): int {
		return 20;
	}

	protected function getTargetRange(): float {
		return 14.0;
	}

	protected function getAttackRange(): float {
		return 2.6;
	}
}
