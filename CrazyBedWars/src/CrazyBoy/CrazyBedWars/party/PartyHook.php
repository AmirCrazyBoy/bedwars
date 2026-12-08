<?php

declare(strict_types=1);

namespace CrazyBoy\CrazyBedWars\party;

use CrazyBoy\CrazyBedWars\arena\ArenaMode;
use CrazyBoy\CrazyBedWars\CrazyBedWars;
use CrazyBoy\CrazyParty\CrazyParty;
use CrazyBoy\CrazyParty\party\Party;
use CrazyBoy\CrazyParty\party\PartyManager;
use pocketmine\player\Player;

class PartyHook {

	private CrazyBedWars $plugin;

	public function __construct(CrazyBedWars $plugin) {
		$this->plugin = $plugin;
	}

	public function isEnabled(): bool {
		return $this->getManager() !== null;
	}

	public function getManager(): ?PartyManager {
		$plugin = $this->plugin->getServer()->getPluginManager()->getPlugin("CrazyParty");
		if (!$plugin instanceof CrazyParty || !$plugin->isEnabled()) {
			return null;
		}

		return $plugin->getPartyManager();
	}

	public function getParty(Player $player): ?Party {
		return $this->getManager()?->getPartyByPlayer($player);
	}

	public function getMembers(Player $player): array {
		return $this->getManager()?->getOnlineMembers($player) ?? [];
	}

	public function canQueue(Player $player, ArenaMode $mode): bool {
		$manager = $this->getManager();
		if ($manager === null) {
			return true;
		}

		$party = $manager->getPartyByPlayer($player);
		if ($party === null) {
			return true;
		}

		if (!$manager->isLeader($player)) {
			$player->sendMessage($this->plugin->getLang()->message("party.not-leader"));
			return false;
		}

		$size = count($manager->getOnlineMembers($player));
		if ($size > $mode->getTeamSize()) {
			$player->sendMessage($this->plugin->getLang()->message("party.too-large", [
				"count" => $size,
				"mode" => $this->plugin->getLang()->get($mode->getLabelKey()),
				"max" => $mode->getTeamSize(),
			]));
			return false;
		}

		return true;
	}
}
