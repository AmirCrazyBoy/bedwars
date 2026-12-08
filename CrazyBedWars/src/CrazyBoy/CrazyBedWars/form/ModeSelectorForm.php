<?php

declare(strict_types=1);

namespace CrazyBoy\CrazyBedWars\form;

use CrazyBoy\CrazyBedWars\arena\ArenaMode;
use CrazyBoy\CrazyBedWars\CrazyBedWars;
use jojoe77777\FormAPI\SimpleForm;
use pocketmine\player\Player;

class ModeSelectorForm {

	private CrazyBedWars $plugin;

	public function __construct(CrazyBedWars $plugin) {
		$this->plugin = $plugin;
	}

	public function open(Player $player): void {
		$player->sendForm($this->build());
	}

	public function build(): SimpleForm {
		$lang = $this->plugin->getLang();
		$modes = ArenaMode::cases();

		$form = new SimpleForm(function (Player $player, ?int $data) use ($modes): void {
			if ($data === null || !isset($modes[$data])) {
				return;
			}

			$this->plugin->getArenaManager()->joinMode($player, $modes[$data]);
		});

		$form->setTitle($lang->get("form.mode.title"));
		$form->setContent($lang->get("form.mode.content"));

		foreach ($modes as $mode) {
			$form->addButton($lang->get("form.mode.button", [
				"mode" => $lang->get($mode->getLabelKey()),
				"min" => $mode->getMinPlayers(),
				"max" => $mode->getMaxPlayers(),
			]));
		}

		return $form;
	}
}
