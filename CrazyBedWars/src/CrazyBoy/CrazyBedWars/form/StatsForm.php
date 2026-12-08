<?php

declare(strict_types=1);

namespace CrazyBoy\CrazyBedWars\form;

use CrazyBoy\CrazyBedWars\CrazyBedWars;
use jojoe77777\FormAPI\SimpleForm;
use pocketmine\player\Player;

class StatsForm {

	private CrazyBedWars $plugin;

	public function __construct(CrazyBedWars $plugin) {
		$this->plugin = $plugin;
	}

	public function open(Player $player): void {
		$player->sendForm($this->buildStats($player));
	}

	public function openTop(Player $player): void {
		$player->sendForm($this->buildTop());
	}

	public function buildStats(Player $player): SimpleForm {
		$lang = $this->plugin->getLang();
		$stats = $this->plugin->getStats()->get($player);

		$form = new SimpleForm(function (Player $player, ?int $data): void {
			if ($data === null) {
				return;
			}

			$player->removeCurrentWindow();
		});

		$form->setTitle($lang->get("form.stats.title"));
		$form->setContent($lang->get("form.stats.content", [
			"wins" => $stats["wins"],
			"losses" => $stats["losses"],
			"kills" => $stats["kills"],
			"final_kills" => $stats["final_kills"],
			"deaths" => $stats["deaths"],
			"final_deaths" => $stats["final_deaths"],
			"beds_broken" => $stats["beds_broken"],
			"games_played" => $stats["games_played"],
		]));
		$form->addButton($lang->get("form.stats.button"));

		return $form;
	}

	public function buildTop(): SimpleForm {
		$lang = $this->plugin->getLang();
		$rows = $this->plugin->getStats()->getTop("wins", 10);

		$form = new SimpleForm(function (Player $player, ?int $data): void {
			if ($data === null) {
				return;
			}

			$player->removeCurrentWindow();
		});

		$form->setTitle($lang->get("form.top.title"));

		if ($rows === []) {
			$form->setContent($lang->get("form.top.empty"));
		} else {
			$lines = [];
			$rank = 1;
			foreach ($rows as $row) {
				$lines[] = $lang->get("form.top.line", [
					"rank" => $rank,
					"name" => $row["name"],
					"value" => $row["value"],
				]);
				$rank++;
			}
			$form->setContent($lang->get("form.top.content", ["column" => "wins"]) . "\n\n" . implode("\n", $lines));
		}

		$form->addButton($lang->get("form.top.button"));

		return $form;
	}
}
