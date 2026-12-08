<?php

declare(strict_types=1);

namespace CrazyBoy\CrazyParty\command;

use CrazyBoy\CrazyParty\CrazyParty;
use pocketmine\command\Command;
use pocketmine\command\CommandExecutor;
use pocketmine\command\CommandSender;
use pocketmine\player\Player;

class PartyCommand implements CommandExecutor {

	private CrazyParty $plugin;

	public function __construct(CrazyParty $plugin) {
		$this->plugin = $plugin;
	}

	public function onCommand(CommandSender $sender, Command $command, string $label, array $args): bool {
		$lang = $this->plugin->getLang();

		if (!$sender instanceof Player) {
			$sender->sendMessage($lang->message("general.in-game-only"));
			return true;
		}

		$manager = $this->plugin->getPartyManager();

		switch (strtolower($args[0] ?? "")) {
			case "":
				$this->plugin->getMenus()->open($sender);
				return true;
			case "create":
				if ($manager->create($sender) !== null) {
					$this->plugin->getMenus()->open($sender);
				}
				return true;
			case "invite":
				if (!isset($args[1])) {
					$sender->sendMessage($lang->get("general.usage"));
					return true;
				}
				$manager->invite($sender, $args[1]);
				return true;
			case "accept":
				$manager->accept($sender, $args[1] ?? null);
				return true;
			case "leave":
				$manager->leave($sender);
				return true;
			case "disband":
				$this->disband($sender);
				return true;
			case "kick":
				if (!isset($args[1])) {
					$sender->sendMessage($lang->get("general.usage"));
					return true;
				}
				$manager->kick($sender, $args[1]);
				return true;
			case "chat":
				$manager->toggleChat($sender);
				return true;
			default:
				$sender->sendMessage($lang->get("general.usage"));
				return true;
		}
	}

	private function disband(Player $player): void {
		$lang = $this->plugin->getLang();
		$manager = $this->plugin->getPartyManager();
		$party = $manager->getPartyByPlayer($player);

		if ($party === null) {
			$player->sendMessage($lang->message("party.not-in-party"));
			return;
		}
		if (!$manager->isLeader($player)) {
			$player->sendMessage($lang->message("party.leader-only"));
			return;
		}

		$manager->disband($party);
	}
}
