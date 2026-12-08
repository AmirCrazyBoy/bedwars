<?php

declare(strict_types=1);

namespace CrazyBoy\CrazyParty;

use CrazyBoy\CrazyParty\command\PartyCommand;
use CrazyBoy\CrazyParty\form\PartyMenus;
use CrazyBoy\CrazyParty\lang\LanguageManager;
use CrazyBoy\CrazyParty\party\PartyManager;
use jojoe77777\FormAPI\CustomForm;
use jojoe77777\FormAPI\ModalForm;
use jojoe77777\FormAPI\SimpleForm;
use pocketmine\plugin\PluginBase;

class CrazyParty extends PluginBase {

	private static CrazyParty $instance;

	private LanguageManager $lang;
	private PartyManager $parties;
	private PartyMenus $menus;

	protected function onLoad(): void {
		self::$instance = $this;

		$this->saveDefaultConfig();
		$this->lang = new LanguageManager($this);
		$this->parties = new PartyManager($this);
		$this->menus = new PartyMenus($this);
	}

	protected function onEnable(): void {
		if (!class_exists(SimpleForm::class) || !class_exists(CustomForm::class) || !class_exists(ModalForm::class)) {
			$this->getLogger()->error("FormAPI is not loaded. Install FormAPI and restart the server.");
			$this->getServer()->getPluginManager()->disablePlugin($this);
			return;
		}

		$this->getServer()->getPluginManager()->registerEvents(new EventListener($this), $this);

		$command = $this->getCommand("party");
		if ($command !== null) {
			$command->setExecutor(new PartyCommand($this));
			$command->setPermissionMessage($this->lang->get("general.no-permission"));
		}
	}

	public static function getInstance(): self {
		return self::$instance;
	}

	public function getLang(): LanguageManager {
		return $this->lang;
	}

	public function getPartyManager(): PartyManager {
		return $this->parties;
	}

	public function getMenus(): PartyMenus {
		return $this->menus;
	}

	public function getMaxMembers(): int {
		return max(2, (int) $this->getConfig()->get("max-members", 4));
	}

	public function getInviteExpire(): int {
		return max(10, (int) $this->getConfig()->get("invite-expire", 60));
	}
}
