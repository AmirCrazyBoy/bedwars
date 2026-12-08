<?php

declare(strict_types=1);

namespace CrazyBoy\CrazyBedWars\lang;

use pocketmine\plugin\PluginBase;
use pocketmine\utils\Config;
use pocketmine\utils\TextFormat as TF;

class LanguageManager {

	private Config $messages;

	public function __construct(PluginBase $plugin) {
		$plugin->saveResource("lang.yml");
		$this->messages = new Config($plugin->getDataFolder() . "lang.yml", Config::YAML);
	}

	public function get(string $key, array $replace = []): string {
		$text = $this->messages->getNested($key, "");
		if (!is_string($text)) {
			return "";
		}

		$text = str_replace("&", TF::ESCAPE, $text);
		foreach ($replace as $name => $value) {
			$text = str_replace("{" . $name . "}", (string) $value, $text);
		}

		return $text;
	}

	public function message(string $key, array $replace = []): string {
		return $this->get("prefix") . $this->get($key, $replace);
	}

	public function has(string $key): bool {
		return is_string($this->messages->getNested($key, null));
	}
}
