<?php

declare(strict_types=1);

namespace CrazyBoy\CrazyBedWars\form;

use CrazyBoy\CrazyBedWars\arena\Arena;
use CrazyBoy\CrazyBedWars\CrazyBedWars;
use jojoe77777\FormAPI\SimpleForm;
use pocketmine\player\Player;

/**
 * Spectator teleporter: lists every player still in the match, grouped by team.
 */
class TeleporterForm {

	private CrazyBedWars $plugin;

	public function __construct(CrazyBedWars $plugin) {
		$this->plugin = $plugin;
	}

	public function open(Player $player, Arena $arena): void {
		$lang = $this->plugin->getLang();
		$targets = [];

		foreach ($arena->getTeams() as $team) {
			foreach ($team->getPlayers() as $member) {
				if (!$member->isOnline() || !$member->isAlive()) {
					continue;
				}

				$targets[] = [$member, $team];
			}
		}

		if ($targets === []) {
			$player->sendMessage($lang->message("spectator.no-targets"));

			return;
		}

		$form = new SimpleForm(function (Player $player, ?int $data) use ($targets): void {
			if ($data === null || !isset($targets[$data])) {
				return;
			}

			$target = $targets[$data][0];
			if (!$target->isOnline() || !$target->isAlive()) {
				return;
			}

			$player->teleport($target->getPosition());
			$player->sendMessage($this->plugin->getLang()->message("spectator.teleported", [
				"player" => $target->getName(),
			]));
		});

		$form->setTitle($lang->get("spectator.title"));
		$form->setContent($lang->get("spectator.content"));

		foreach ($targets as [$member, $team]) {
			$form->addButton($member->getName() . "\n" . $team->getDisplayName());
		}

		$player->sendForm($form);
	}
}
