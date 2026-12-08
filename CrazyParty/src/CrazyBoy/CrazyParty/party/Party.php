<?php

declare(strict_types=1);

namespace CrazyBoy\CrazyParty\party;

class Party {

	private string $leaderId;
	private int $maxMembers;

	private array $members = [];
	private array $invites = [];

	public function __construct(string $leaderId, string $leaderName, int $maxMembers) {
		$this->leaderId = $leaderId;
		$this->maxMembers = $maxMembers;
		$this->members[$leaderId] = $leaderName;
	}

	public function getLeaderId(): string {
		return $this->leaderId;
	}

	public function getLeaderName(): string {
		return $this->members[$this->leaderId] ?? "";
	}

	public function getMembers(): array {
		return $this->members;
	}

	public function getMemberNames(): array {
		return array_values($this->members);
	}

	public function getMemberName(string $uuid): string {
		return $this->members[$uuid] ?? "";
	}

	public function findMemberId(string $name): ?string {
		foreach ($this->members as $uuid => $memberName) {
			if (strcasecmp($memberName, $name) === 0) {
				return $uuid;
			}
		}

		return null;
	}

	public function count(): int {
		return count($this->members);
	}

	public function getMaxMembers(): int {
		return $this->maxMembers;
	}

	public function isFull(): bool {
		return $this->count() >= $this->maxMembers;
	}

	public function isMember(string $uuid): bool {
		return isset($this->members[$uuid]);
	}

	public function isLeader(string $uuid): bool {
		return $this->leaderId === $uuid;
	}

	public function addMember(string $uuid, string $name): void {
		$this->members[$uuid] = $name;
	}

	public function removeMember(string $uuid): void {
		unset($this->members[$uuid]);
	}

	public function setLeader(string $uuid): void {
		if (isset($this->members[$uuid])) {
			$this->leaderId = $uuid;
		}
	}

	public function addInvite(string $name, int $expiresAt): void {
		$this->invites[strtolower($name)] = $expiresAt;
	}

	public function hasInvite(string $name): bool {
		$key = strtolower($name);

		return isset($this->invites[$key]) && $this->invites[$key] > time();
	}

	public function removeInvite(string $name): void {
		unset($this->invites[strtolower($name)]);
	}

	public function getInvites(): array {
		$now = time();
		$valid = [];
		foreach ($this->invites as $name => $expiresAt) {
			if ($expiresAt > $now) {
				$valid[$name] = $expiresAt;
			}
		}

		$this->invites = $valid;

		return $valid;
	}
}
