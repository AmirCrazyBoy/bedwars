<?php

declare(strict_types=1);

namespace CrazyBoy\CrazyParty;

use pocketmine\event\Listener;
use pocketmine\event\player\PlayerChatEvent;
use pocketmine\event\player\PlayerQuitEvent;

class EventListener implements Listener {

	private CrazyParty $plugin;

	public function __construct(CrazyParty $plugin) {
		$this->plugin = $plugin;
	}

	public function onQuit(PlayerQuitEvent $event): void {
		$this->plugin->getPartyManager()->handleQuit($event->getPlayer());
	}

	public function onChat(PlayerChatEvent $event): void {
		$player = $event->getPlayer();
		$manager = $this->plugin->getPartyManager();

		if (!$manager->isChatEnabled($player) || $manager->getPartyByPlayer($player) === null) {
			return;
		}

		$event->cancel();

		$message = $this->plugin->getLang()->get("chat.format", [
			"player" => $player->getName(),
			"message" => $event->getMessage(),
		]);

		foreach ($manager->getOnlineMembers($player) as $member) {
			$member->sendMessage($message);
		}
	}
}
