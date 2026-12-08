<?php

declare(strict_types=1);

namespace CrazyBoy\CrazyBedWars\entity;

use CrazyBoy\CrazyBedWars\arena\Arena;
use CrazyBoy\CrazyBedWars\arena\Team;
use pocketmine\entity\Living;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\player\GameMode;
use pocketmine\player\Player;

/**
 * Shared behaviour for the team guards sold in the shop (iron golem, silverfish). PocketMine has
 * no AI for mobs, so these entities only know how to walk to the closest enemy and punch them.
 */
abstract class TeamMinion extends Living {

	/** How far below the team spawn a guard may fall before it is put back. */
	private const VOID_MARGIN = 5.0;

	private ?Arena $arena = null;
	private ?Team $team = null;
	private int $attackCooldown = 0;
	private int $retargetCooldown = 0;
	private ?Player $target = null;

	abstract protected function getMinionHealth(): int;

	abstract protected function getMoveSpeed(): float;

	abstract protected function getAttackDamage(): float;

	abstract protected function getAttackInterval(): int;

	abstract protected function getTargetRange(): float;

	abstract protected function getAttackRange(): float;

	protected function getJumpPower(): float {
		return 0.42;
	}

	public function initEntity(CompoundTag $nbt): void {
		parent::initEntity($nbt);

		$health = $this->getMinionHealth();
		$this->setMaxHealth($health);
		$this->setHealth((float) $health);
		$this->setCanSaveWithChunk(false);
	}

	public function setOwner(Arena $arena, Team $team): void {
		$this->arena = $arena;
		$this->team = $team;
	}

	public function getArena(): ?Arena {
		return $this->arena;
	}

	protected function entityBaseTick(int $tickDiff = 1): bool {
		$hasUpdate = parent::entityBaseTick($tickDiff);

		if ($this->attackCooldown > 0) {
			$this->attackCooldown -= $tickDiff;
		}

		if (!$this->isAlive()) {
			return $hasUpdate;
		}

		$this->keepOnIsland();

		if ($this->retargetCooldown > 0) {
			$this->retargetCooldown -= $tickDiff;
		} else {
			$this->retargetCooldown = 10;
			$this->target = $this->findTarget();
		}

		$target = $this->target;
		if ($target === null || !$target->isOnline() || !$target->isAlive()) {
			return $hasUpdate;
		}

		$this->lookAt($target->getEyePos());

		$distance = $this->getPosition()->distance($target->getPosition());
		if ($distance <= $this->getAttackRange()) {
			$this->setMotion(new Vector3(0.0, $this->getMotion()->y, 0.0));

			if ($this->attackCooldown <= 0) {
				$this->attackCooldown = $this->getAttackInterval();
				$target->attack(new EntityDamageByEntityEvent($this, $target, EntityDamageEvent::CAUSE_ENTITY_ATTACK, $this->getAttackDamage()));
			}

			return true;
		}

		$direction = $target->getPosition()->subtractVector($this->getPosition());
		$direction->y = 0.0;

		if ($direction->lengthSquared() < 0.0001) {
			return $hasUpdate;
		}

		$direction = $direction->normalize();

		// Guards never walk off the island: stop at the edge instead of chasing into the void.
		if (!$this->hasGroundAhead($direction)) {
			$this->setMotion(new Vector3(0.0, $this->getMotion()->y, 0.0));

			return $hasUpdate;
		}

		$speed = $this->getMoveSpeed();
		$motion = $this->getMotion();

		$this->setMotion(new Vector3($direction->x * $speed, $motion->y, $direction->z * $speed));

		if ($this->isOnGround()) {
			$front = $this->getPosition()->addVector($direction->multiply(1.2));
			$block = $this->getWorld()->getBlockAt((int) floor($front->x), (int) floor($this->getPosition()->y), (int) floor($front->z));
			if ($block->isSolid()) {
				$this->setMotion(new Vector3($direction->x * $speed, $this->getJumpPower(), $direction->z * $speed));
			}
		}

		return true;
	}

	private function hasGroundAhead(Vector3 $direction): bool {
		$next = $this->getPosition()->addVector($direction->multiply(1.2));
		$groundY = (int) floor($this->getPosition()->y) - 1;

		return $this->getWorld()->getBlockAt((int) floor($next->x), $groundY, (int) floor($next->z))->isSolid();
	}

	/**
	 * Knocked off the island (fireball, knockback stick) or walked off before the edge check could
	 * stop it: put the guard back on its team spawn instead of letting it fall into the void.
	 */
	private function keepOnIsland(): void {
		$spawn = $this->team?->getSpawn();
		if ($spawn === null) {
			return;
		}

		if ($this->getPosition()->y >= $spawn->getY() - self::VOID_MARGIN) {
			return;
		}

		$this->teleport($spawn);
		$this->setMotion(new Vector3(0.0, 0.0, 0.0));
	}

	private function findTarget(): ?Player {
		$arena = $this->arena;
		$team = $this->team;

		if ($arena === null || $team === null || $arena->getState() !== Arena::STATE_IN_GAME) {
			return null;
		}

		$best = null;
		$bestDistance = $this->getTargetRange() ** 2;

		foreach ($arena->getPlayers() as $player) {
			if (!$player->isOnline() || !$player->isAlive() || $player->getGamemode() === GameMode::SPECTATOR()) {
				continue;
			}

			if ($arena->getTeamByPlayer($player) === $team) {
				continue;
			}

			$distance = $player->getPosition()->distanceSquared($this->getPosition());
			if ($distance >= $bestDistance) {
				continue;
			}

			$bestDistance = $distance;
			$best = $player;
		}

		return $best;
	}
}
