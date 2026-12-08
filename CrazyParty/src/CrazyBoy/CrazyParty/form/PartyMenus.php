<?php

declare(strict_types=1);

namespace CrazyBoy\CrazyParty\form;

use CrazyBoy\CrazyParty\CrazyParty;
use CrazyBoy\CrazyParty\party\Party;
use jojoe77777\FormAPI\CustomForm;
use jojoe77777\FormAPI\ModalForm;
use jojoe77777\FormAPI\SimpleForm;
use pocketmine\player\Player;

class PartyMenus {

	private CrazyParty $plugin;

	public function __construct(CrazyParty $plugin) {
		$this->plugin = $plugin;
	}

	public function open(Player $player): void {
		$party = $this->plugin->getPartyManager()->getPartyByPlayer($player);

		if ($party === null) {
			$this->openMain($player);
			return;
		}
		if ($party->isLeader($player->getUniqueId()->toString())) {
			$this->openLeader($player, $party);
			return;
		}

		$this->openMember($player, $party);
	}

	private function openMain(Player $player): void {
		$lang = $this->plugin->getLang();
		$invites = count($this->plugin->getPartyManager()->getInvitesFor($player));

		$form = new SimpleForm(function (Player $player, ?int $data): void {
			if ($data === null) {
				return;
			}

			switch ($data) {
				case 0:
					$party = $this->plugin->getPartyManager()->create($player);
					if ($party !== null) {
						$this->openLeader($player, $party);
					}
					break;
				case 1:
					$this->openInvites($player);
					break;
			}
		});

		$form->setTitle($lang->get("forms.party.title"));
		$form->setContent($lang->get("forms.main.no-party-content"));
		$form->addButton($lang->get("forms.main.button-create"));
		$form->addButton($lang->get("forms.main.button-invites", ["count" => $invites]));
		$form->addButton($lang->get("forms.main.button-close"));

		$player->sendForm($form);
	}

	private function openLeader(Player $player, Party $party): void {
		$lang = $this->plugin->getLang();

		$form = new SimpleForm(function (Player $player, ?int $data): void {
			if ($data === null) {
				return;
			}

			$party = $this->plugin->getPartyManager()->getPartyByPlayer($player);
			if ($party === null) {
				return;
			}

			switch ($data) {
				case 0:
					$this->openInviteForm($player);
					break;
				case 1:
					$this->openManage($player, $party);
					break;
				case 2:
					$this->plugin->getPartyManager()->toggleChat($player);
					$this->openLeader($player, $party);
					break;
				case 3:
					$this->openDisbandConfirm($player, $party);
					break;
			}
		});

		$form->setTitle($lang->get("forms.party.title"));
		$form->setContent($this->partyContent($party));
		$form->addButton($lang->get("forms.main.button-invite"));
		$form->addButton($lang->get("forms.main.button-manage"));
		$form->addButton($lang->get($this->chatButtonKey($player)));
		$form->addButton($lang->get("forms.main.button-disband"));
		$form->addButton($lang->get("forms.main.button-close"));

		$player->sendForm($form);
	}

	private function openMember(Player $player, Party $party): void {
		$lang = $this->plugin->getLang();

		$form = new SimpleForm(function (Player $player, ?int $data): void {
			if ($data === null) {
				return;
			}

			switch ($data) {
				case 0:
					$this->plugin->getPartyManager()->toggleChat($player);
					$this->open($player);
					break;
				case 1:
					$this->plugin->getPartyManager()->leave($player);
					break;
			}
		});

		$form->setTitle($lang->get("forms.party.title"));
		$form->setContent($this->partyContent($party));
		$form->addButton($lang->get($this->chatButtonKey($player)));
		$form->addButton($lang->get("forms.main.button-leave"));
		$form->addButton($lang->get("forms.main.button-close"));

		$player->sendForm($form);
	}

	private function openInvites(Player $player): void {
		$lang = $this->plugin->getLang();
		$invites = $this->plugin->getPartyManager()->getInvitesFor($player);

		$form = new SimpleForm(function (Player $player, ?int $data) use ($invites): void {
			if ($data === null) {
				return;
			}
			if (!isset($invites[$data])) {
				$this->open($player);
				return;
			}

			$this->openInviteConfirm($player, $invites[$data]);
		});

		$form->setTitle($lang->get("forms.invites.title"));
		$form->setContent($lang->get("forms.invites.content", ["count" => count($invites)]));
		foreach ($invites as $party) {
			$form->addButton($lang->get("forms.invites.button", [
				"leader" => $party->getLeaderName(),
				"count" => $party->count(),
				"max" => $party->getMaxMembers(),
			]));
		}
		$form->addButton($lang->get("forms.invites.button-back"));

		$player->sendForm($form);
	}

	private function openInviteConfirm(Player $player, Party $party): void {
		$lang = $this->plugin->getLang();

		$form = new ModalForm(function (Player $player, ?bool $data) use ($party): void {
			if ($data === null) {
				return;
			}
			if (!$data) {
				$party->removeInvite($player->getName());
				return;
			}

			$this->plugin->getPartyManager()->accept($player, $party->getLeaderName());
		});

		$form->setTitle($lang->get("forms.confirm.invite-title"));
		$form->setContent($lang->get("forms.confirm.invite-content", ["leader" => $party->getLeaderName()]));
		$form->setButton1($lang->get("forms.confirm.accept"));
		$form->setButton2($lang->get("forms.confirm.deny"));

		$player->sendForm($form);
	}

	private function openInviteForm(Player $player): void {
		$candidates = [];
		foreach ($this->plugin->getServer()->getOnlinePlayers() as $online) {
			if ($this->plugin->getPartyManager()->getPartyByPlayer($online) === null) {
				$candidates[] = $online->getName();
			}
		}

		$player->sendForm($this->buildInviteForm($candidates));
	}

	public function buildInviteForm(array $candidates): CustomForm {
		$lang = $this->plugin->getLang();

		$form = new CustomForm(function (Player $player, ?array $data) use ($candidates): void {
			if ($data === null) {
				return;
			}

			$picked = "";
			if (count($data) > 1) {
				$picked = is_int($data[0]) ? ($candidates[$data[0]] ?? "") : "";
				$typed = trim((string) ($data[1] ?? ""));
			} else {
				$typed = trim((string) ($data[0] ?? ""));
			}

			$name = $typed !== "" ? $typed : $picked;
			if ($name === "") {
				return;
			}

			$this->plugin->getPartyManager()->invite($player, $name);
		});

		$form->setTitle($lang->get("forms.invite.title"));
		if (count($candidates) > 0) {
			$form->addDropdown($lang->get("forms.invite.dropdown"), $candidates, 0);
		}
		$form->addInput($lang->get("forms.invite.input"), $lang->get("forms.invite.placeholder"), "");

		return $form;
	}

	private function openManage(Player $player, Party $party): void {
		$lang = $this->plugin->getLang();
		$names = [];
		foreach ($party->getMembers() as $uuid => $name) {
			if ($uuid !== $party->getLeaderId()) {
				$names[] = $name;
			}
		}

		$form = new SimpleForm(function (Player $player, ?int $data) use ($names): void {
			if ($data === null) {
				return;
			}
			if (!isset($names[$data])) {
				$this->open($player);
				return;
			}

			$this->openMemberActions($player, $names[$data]);
		});

		$form->setTitle($lang->get("forms.manage.title"));
		$form->setContent($lang->get("forms.manage.content"));
		foreach ($names as $name) {
			$role = strcasecmp($name, $party->getLeaderName()) === 0
				? $lang->get("forms.manage.role-leader")
				: $lang->get("forms.manage.role-member");
			$form->addButton($lang->get("forms.manage.button", ["player" => $name, "role" => $role]));
		}
		$form->addButton($lang->get("forms.manage.button-back"));

		$player->sendForm($form);
	}

	private function openMemberActions(Player $player, string $targetName): void {
		$lang = $this->plugin->getLang();

		$form = new SimpleForm(function (Player $player, ?int $data) use ($targetName): void {
			if ($data === null) {
				return;
			}

			switch ($data) {
				case 0:
					$this->plugin->getPartyManager()->kick($player, $targetName);
					break;
				case 1:
					$this->plugin->getPartyManager()->promote($player, $targetName);
					break;
				default:
					$this->open($player);
					break;
			}
		});

		$form->setTitle($lang->get("forms.member.title"));
		$form->setContent($lang->get("forms.member.content", ["player" => $targetName]));
		$form->addButton($lang->get("forms.member.button-kick"));
		$form->addButton($lang->get("forms.member.button-promote"));
		$form->addButton($lang->get("forms.member.button-back"));

		$player->sendForm($form);
	}

	private function openDisbandConfirm(Player $player, Party $party): void {
		$lang = $this->plugin->getLang();

		$form = new ModalForm(function (Player $player, ?bool $data): void {
			if ($data !== true) {
				return;
			}

			$manager = $this->plugin->getPartyManager();
			$party = $manager->getPartyByPlayer($player);
			if ($party === null || !$manager->isLeader($player)) {
				return;
			}

			$manager->disband($party);
		});

		$form->setTitle($lang->get("forms.confirm.disband-title"));
		$form->setContent($lang->get("forms.confirm.disband-content"));
		$form->setButton1($lang->get("forms.confirm.yes"));
		$form->setButton2($lang->get("forms.confirm.no"));

		$player->sendForm($form);
	}

	private function partyContent(Party $party): string {
		$lang = $this->plugin->getLang();
		$lines = [];
		foreach ($party->getMembers() as $uuid => $name) {
			$lines[] = $lang->get($uuid === $party->getLeaderId() ? "forms.party.leader-line" : "forms.party.member-line", ["player" => $name]);
		}

		return $lang->get("forms.party.content", [
			"leader" => $party->getLeaderName(),
			"count" => $party->count(),
			"max" => $party->getMaxMembers(),
			"members" => implode("\n", $lines),
		]);
	}

	private function chatButtonKey(Player $player): string {
		return $this->plugin->getPartyManager()->isChatEnabled($player)
			? "forms.main.button-chat-on"
			: "forms.main.button-chat-off";
	}
}
