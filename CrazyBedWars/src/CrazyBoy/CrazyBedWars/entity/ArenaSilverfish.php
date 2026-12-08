<?php

declare(strict_types=1);

namespace CrazyBoy\CrazyBedWars\entity;

use pocketmine\entity\EntitySizeInfo;
use pocketmine\network\mcpe\protocol\types\entity\EntityIds;

class ArenaSilverfish extends TeamMinion {

	public static function getNetworkTypeId(): string {
		return EntityIds::SILVERFISH;
	}

	protected function getInitialSizeInfo(): EntitySizeInfo {
		return new EntitySizeInfo(0.3, 0.4, 0.2);
	}

	public function getName(): string {
		return "Silverfish";
	}

	protected function getMinionHealth(): int {
		return 8;
	}

	protected function getMoveSpeed(): float {
		return 0.32;
	}

	protected function getAttackDamage(): float {
		return 1.5;
	}

	protected function getAttackInterval(): int {
		return 10;
	}

	protected function getTargetRange(): float {
		return 12.0;
	}

	protected function getAttackRange(): float {
		return 1.6;
	}

	protected function getJumpPower(): float {
		return 0.5;
	}
}
