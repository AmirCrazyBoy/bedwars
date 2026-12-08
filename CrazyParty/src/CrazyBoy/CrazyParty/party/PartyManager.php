<?php

declare(strict_types=1);

namespace CrazyBoy\CrazyParty\party;

use CrazyBoy\CrazyParty\CrazyParty;
use pocketmine\player\Player;

class PartyManager {

	private CrazyParty $plugin;

	private array $parties = [];
	private array $byPlayer = [];
	private array $chat = [];

	public function __construct(CrazyParty $plugin) {
		$this->plugin = $plugin;
	}

	public function getPartyByPlayer(Player $player): ?Party {
		return $this->byPlayer[$player->getUniqueId()->toString()] ?? null;
	}

	public function isLeader(Player $player): bool {
		$party = $this->getPartyByPlayer($player);

		return $party !== null && $party->isLeader($player->getUniqueId()->toString());
	}

	public function getOnlineMembers(Player $player): array {
		$party = $this->getPartyByPlayer($player);
		if ($party === null) {
			return [];
		}

		return $this->onlineMembersOf($party);
	}

	public function getParties(): array {
		return $this->parties;
	}

	public function getInvitesFor(Player $player): array {
		$invites = [];
		foreach ($this->parties as $party) {
			if ($party->hasInvite($player->getName())) {
				$invites[] = $party;
			}
		}

		return $invites;
	}

	public function create(Player $player): ?Party {
		$lang = $this->plugin->getLang();
		$id = $player->getUniqueId()->toString();

		if (isset($this->byPlayer[$id])) {
			$player->sendMessage($lang->message("party.already-in-party"));
			return null;
		}

		$party = new Party($id, $player->getName(), $this->plugin->getMaxMembers());
		$this->parties[] = $party;
		$this->byPlayer[$id] = $party;

		$player->sendMessage($lang->message("party.created"));

		return $party;
	}

	public function invite(Player $player, string $targetName): bool {
		$lang = $this->plugin->getLang();
		$party = $this->getPartyByPlayer($player);

		if ($party === null) {
			$player->sendMessage($lang->message("party.not-in-party"));
			return false;
		}
		if (!$party->isLeader($player->getUniqueId()->toString())) {
			$player->sendMessage($lang->message("party.leader-only"));
			return false;
		}

		$target = $this->plugin->getServer()->getPlayerExact($targetName);
		if ($target === null) {
			$player->sendMessage($lang->message("general.player-not-found", ["player" => $targetName]));
			return false;
		}
		if ($target->getUniqueId()->toString() === $player->getUniqueId()->toString()) {
			$player->sendMessage($lang->message("party.target-self"));
			return false;
		}
		if ($party->isMember($target->getUniqueId()->toString())) {
			$player->sendMessage($lang->message("party.already-member", ["player" => $target->getName()]));
			return false;
		}
		if ($this->getPartyByPlayer($target) !== null) {
			$player->sendMessage($lang->message("party.target-busy", ["player" => $target->getName()]));
			return false;
		}
		if ($party->isFull()) {
			$player->sendMessage($lang->message("party.full", ["max" => $party->getMaxMembers()]));
			return false;
		}

		$party->addInvite($target->getName(), time() + $this->plugin->getInviteExpire());

		$player->sendMessage($lang->message("party.invite-sent", ["player" => $target->getName()]));
		$target->sendMessage($lang->message("party.invite-received", ["leader" => $player->getName()]));

		return true;
	}

	public function accept(Player $player, ?string $leaderName = null): bool {
		$lang = $this->plugin->getLang();

		if ($this->getPartyByPlayer($player) !== null) {
			$player->sendMessage($lang->message("party.already-in-party"));
			return false;
		}

		$party = null;
		foreach ($this->parties as $candidate) {
			if (!$candidate->hasInvite($player->getName())) {
				continue;
			}
			if ($leaderName === null || strcasecmp($candidate->getLeaderName(), $leaderName) === 0) {
				$party = $candidate;
				break;
			}
		}

		if ($party === null) {
			$player->sendMessage($leaderName === null
				? $lang->message("party.invite-none")
				: $lang->message("party.invite-missing", ["leader" => $leaderName]));
			return false;
		}
		if ($party->isFull()) {
			$party->removeInvite($player->getName());
			$player->sendMessage($lang->message("party.full", ["max" => $party->getMaxMembers()]));

			return false;
		}

		$party->removeInvite($player->getName());
		$party->addMember($player->getUniqueId()->toString(), $player->getName());
		$this->byPlayer[$player->getUniqueId()->toString()] = $party;

		foreach ($this->onlineMembersOf($party) as $member) {
			$member->sendMessage($lang->message("party.joined", ["player" => $player->getName()]));
		}

		return true;
	}

	public function leave(Player $player): void {
		$party = $this->getPartyByPlayer($player);
		if ($party === null) {
			$player->sendMessage($this->plugin->getLang()->message("party.not-in-party"));
			return;
		}

		$this->detach($party, $player);
	}

	public function kick(Player $player, string $targetName): bool {
		$lang = $this->plugin->getLang();
		$party = $this->getPartyByPlayer($player);

		if ($party === null) {
			$player->sendMessage($lang->message("party.not-in-party"));
			return false;
		}
		if (!$party->isLeader($player->getUniqueId()->toString())) {
			$player->sendMessage($lang->message("party.leader-only"));
			return false;
		}

		$targetId = $party->findMemberId($targetName);
		if ($targetId === null) {
			$player->sendMessage($lang->message("party.member-not-found", ["player" => $targetName]));
			return false;
		}
		if ($targetId === $player->getUniqueId()->toString()) {
			$player->sendMessage($lang->message("party.target-self"));
			return false;
		}

		$removedName = $party->getMemberName($targetId);
		unset($this->byPlayer[$targetId], $this->chat[$targetId]);
		$party->removeMember($targetId);

		$target = $this->plugin->getServer()->getPlayerExact($removedName);
		if ($target !== null) {
			$target->sendMessage($lang->message("party.kicked-self", ["leader" => $player->getName()]));
		}

		foreach ($this->onlineMembersOf($party) as $member) {
			$member->sendMessage($lang->message("party.kicked", ["player" => $removedName]));
		}

		return true;
	}

	public function promote(Player $player, string $targetName): bool {
		$lang = $this->plugin->getLang();
		$party = $this->getPartyByPlayer($player);

		if ($party === null) {
			$player->sendMessage($lang->message("party.not-in-party"));
			return false;
		}
		if (!$party->isLeader($player->getUniqueId()->toString())) {
			$player->sendMessage($lang->message("party.leader-only"));
			return false;
		}

		$targetId = $party->findMemberId($targetName);
		if ($targetId === null) {
			$player->sendMessage($lang->message("party.member-not-found", ["player" => $targetName]));
			return false;
		}
		if ($targetId === $player->getUniqueId()->toString()) {
			$player->sendMessage($lang->message("party.target-self"));
			return false;
		}

		$party->setLeader($targetId);

		foreach ($this->onlineMembersOf($party) as $member) {
			$member->sendMessage($lang->message("party.promoted", ["player" => $party->getLeaderName()]));
		}

		return true;
	}

	public function disband(Party $party): void {
		$members = $this->onlineMembersOf($party);
		$this->dropParty($party);

		$message = $this->plugin->getLang()->message("party.disbanded");
		foreach ($members as $member) {
			$member->sendMessage($message);
		}
	}

	public function handleQuit(Player $player): void {
		$party = $this->getPartyByPlayer($player);
		if ($party === null) {
			unset($this->chat[$player->getUniqueId()->toString()]);
			return;
		}

		$this->detach($party, $player);
	}

	public function toggleChat(Player $player): void {
		$lang = $this->plugin->getLang();
		$id = $player->getUniqueId()->toString();

		if (!isset($this->byPlayer[$id])) {
			$player->sendMessage($lang->message("party.not-in-party"));
			return;
		}

		if (!empty($this->chat[$id])) {
			unset($this->chat[$id]);
			$player->sendMessage($lang->message("chat.disabled"));
			return;
		}

		$this->chat[$id] = true;
		$player->sendMessage($lang->message("chat.enabled"));
	}

	public function isChatEnabled(Player $player): bool {
		return !empty($this->chat[$player->getUniqueId()->toString()]);
	}

	private function detach(Party $party, Player $player): void {
		$lang = $this->plugin->getLang();
		$id = $player->getUniqueId()->toString();

		unset($this->byPlayer[$id], $this->chat[$id]);
		$party->removeMember($id);

		if ($party->count() === 0) {
			$this->dropParty($party);
			return;
		}

		if ($party->isLeader($id)) {
			$nextId = array_key_first($party->getMembers());
			$party->setLeader((string) $nextId);

			foreach ($this->onlineMembersOf($party) as $member) {
				$member->sendMessage($lang->message("party.leader-transferred", [
					"leader" => $player->getName(),
					"player" => $party->getLeaderName(),
				]));
			}
			return;
		}

		foreach ($this->onlineMembersOf($party) as $member) {
			$member->sendMessage($lang->message("party.left", ["player" => $player->getName()]));
		}
	}

	private function dropParty(Party $party): void {
		foreach (array_keys($party->getMembers()) as $id) {
			unset($this->byPlayer[$id], $this->chat[$id]);
		}

		$this->parties = array_values(array_filter($this->parties, static fn(Party $other): bool => $other !== $party));
	}

	private function onlineMembersOf(Party $party): array {
		$online = [];
		foreach ($party->getMemberNames() as $name) {
			$member = $this->plugin->getServer()->getPlayerExact($name);
			if ($member !== null && $member->isOnline()) {
				$online[] = $member;
			}
		}

		return $online;
	}
}
