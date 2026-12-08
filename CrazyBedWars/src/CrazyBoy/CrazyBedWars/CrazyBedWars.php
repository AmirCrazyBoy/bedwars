<?php

declare(strict_types=1);

namespace CrazyBoy\CrazyBedWars;

use CrazyBoy\CrazyBedWars\arena\Arena;
use CrazyBoy\CrazyBedWars\arena\ArenaManager;
use CrazyBoy\CrazyBedWars\arena\Team;
use CrazyBoy\CrazyBedWars\arena\WorldResetter;
use CrazyBoy\CrazyBedWars\command\BedWarsCommand;
use CrazyBoy\CrazyBedWars\entity\ArenaGolem;
use CrazyBoy\CrazyBedWars\entity\ArenaSilverfish;
use CrazyBoy\CrazyBedWars\entity\TeamMinion;
use CrazyBoy\CrazyBedWars\lang\LanguageManager;
use CrazyBoy\CrazyBedWars\party\PartyHook;
use CrazyBoy\CrazyBedWars\scorehud\ScoreHudManager;
use CrazyBoy\CrazyBedWars\shop\ItemShopMenu;
use CrazyBoy\CrazyBedWars\shop\ShopVillager;
use CrazyBoy\CrazyBedWars\shop\UpgradeShopMenu;
use CrazyBoy\CrazyBedWars\stats\StatsManager;
use muqsit\invmenu\InvMenuHandler;
use pocketmine\entity\EntityDataHelper;
use pocketmine\entity\EntityFactory;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\player\Player;
use pocketmine\plugin\PluginBase;
use pocketmine\scheduler\ClosureTask;
use pocketmine\world\World;

class CrazyBedWars extends PluginBase {

	private static CrazyBedWars $instance;

	private LanguageManager $lang;
	private StatsManager $stats;
	private ScoreHudManager $scorehud;
	private PartyHook $party;
	private ArenaManager $arenas;
	private ShopVillager $villagers;

	/** @var array<string, true> players who must be placed in the lobby once their respawn finishes */
	private array $lobbyRespawnQueue = [];

	protected function onLoad(): void {
		self::$instance = $this;

		$this->registerEntities();

		$this->saveDefaultConfig();
		$this->lang = new LanguageManager($this);
		$this->stats = new StatsManager($this);
		$this->scorehud = new ScoreHudManager($this);
		$this->party = new PartyHook($this);
		$this->arenas = new ArenaManager($this);
		$this->villagers = new ShopVillager($this);
	}

	/**
	 * PocketMine refuses to add entities that are not known to EntityFactory, so the golem and the
	 * silverfish used by the shop items have to be registered before the first arena is loaded.
	 */
	private function registerEntities(): void {
		$factory = EntityFactory::getInstance();

		$minions = [
			ArenaGolem::class => "bedwars_iron_golem",
			ArenaSilverfish::class => "bedwars_silverfish",
		];

		foreach ($minions as $class => $saveName) {
			if ($factory->isRegistered($class)) {
				continue;
			}

			$factory->register(
				$class,
				static function (World $world, CompoundTag $nbt) use ($class): TeamMinion {
					/** @var TeamMinion $minion */
					$minion = new $class(EntityDataHelper::parseLocation($nbt, $world), $nbt);

					return $minion;
				},
				[$saveName]
			);
		}
	}

	protected function onEnable(): void {
		if (!class_exists(InvMenuHandler::class)) {
			$this->getLogger()->error("InvMenu is not loaded. Install the InvMenu virion and restart the server.");
			$this->getServer()->getPluginManager()->disablePlugin($this);
			return;
		}

		if (!InvMenuHandler::isRegistered()) {
			InvMenuHandler::register($this);
		}

		$this->arenas->load();

		$this->arenas->setWorldRestorer(function (Arena $arena): void {
			(new WorldResetter($this))->restore($arena);
		});

		$this->villagers->setItemShopHandler(function (Player $player, Arena $arena, Team $team): void {
			(new ItemShopMenu($this))->open($player, $arena, $team);
		});

		$this->villagers->setUpgradeShopHandler(function (Player $player, Arena $arena, Team $team): void {
			(new UpgradeShopMenu($this))->open($player, $arena, $team);
		});

		$this->getServer()->getPluginManager()->registerEvents(new EventListener($this), $this);
		$this->villagers->spawnAll();

		foreach ($this->arenas->getArenas() as $arena) {
			$missing = $this->villagers->getMissingUpgradeShops($arena);
			if ($missing === []) {
				continue;
			}

			$this->getLogger()->info("Arena " . $arena->getName() . ": no upgrade shop set for " . implode(", ", $missing) . ". Run /bw setupgradeshop " . $arena->getName() . " <team>.");
		}

		$command = $this->getCommand("bedwars");
		if ($command !== null) {
			$command->setExecutor(new BedWarsCommand($this));
			$command->setPermissionMessage($this->lang->get("general.no-permission"));
		}

		if ($this->scorehud->isEnabled()) {
			$this->getServer()->getPluginManager()->registerEvents($this->scorehud, $this);
		}

		$this->getScheduler()->scheduleRepeatingTask(new ClosureTask(function (): void {
			$this->arenas->tick();
		}), 1);

		$this->getScheduler()->scheduleRepeatingTask(new ClosureTask(function (): void {
			$this->scorehud->updateAll();
		}), 20);

		$this->getScheduler()->scheduleRepeatingTask(new ClosureTask(function (): void {
			$this->villagers->spawnAll();
		}), 60);
	}

	protected function onDisable(): void {
		foreach ($this->arenas->getArenas() as $arena) {
			$arena->releasePlayers();
		}

		$this->villagers->despawnAll();
		$this->arenas->save();
		$this->stats->close();
	}

	public static function getInstance(): self {
		return self::$instance;
	}

	public function getLang(): LanguageManager {
		return $this->lang;
	}

	public function getStats(): StatsManager {
		return $this->stats;
	}

	public function getScoreHud(): ScoreHudManager {
		return $this->scorehud;
	}

	public function getParty(): PartyHook {
		return $this->party;
	}

	public function getArenaManager(): ArenaManager {
		return $this->arenas;
	}

	public function getShopVillager(): ShopVillager {
		return $this->villagers;
	}

	public function getCountdown(): int {
		return max(5, (int) $this->getConfig()->get("countdown", 20));
	}

	public function getRespawnDelay(): int {
		return max(1, (int) $this->getConfig()->get("respawn-delay", 5));
	}

	public function getRestartDelay(): int {
		return max(1, (int) $this->getConfig()->get("restart-delay", 10));
	}

	public function getVoidY(): int {
		return (int) $this->getConfig()->get("void-y", 10);
	}

	/**
	 * Speed of the thrown fireball in blocks per tick, tunable in config.yml.
	 */
	public function getFireballSpeed(): float {
		return max(0.1, (float) $this->getConfig()->get("fireball-speed", 1.4));
	}

	/**
	 * Explosion knockback read from config.yml, with the shipped defaults as a fallback.
	 *
	 * @return array{horizontal: float, vertical: float}
	 */
	public function getKnockback(string $type, float $defaultHorizontal, float $defaultVertical): array {
		$config = $this->getConfig();

		return [
			"horizontal" => max(0.0, (float) $config->getNested("knockback." . $type . ".horizontal", $defaultHorizontal)),
			"vertical" => max(0.0, (float) $config->getNested("knockback." . $type . ".vertical", $defaultVertical)),
		];
	}

	/**
	 * Marks a dead player to be moved to the lobby as soon as the respawn completes. Teleporting
	 * or healing a player while they are still on the death screen keeps PocketMine's network
	 * session on DeathPacketHandler, which silently drops movement and commands until relog.
	 */
	public function queueLobbyRespawn(Player $player): void {
		$this->lobbyRespawnQueue[$player->getUniqueId()->toString()] = true;
	}

	public function hasQueuedLobbyRespawn(Player $player): bool {
		return isset($this->lobbyRespawnQueue[$player->getUniqueId()->toString()]);
	}

	public function clearQueuedLobbyRespawn(Player $player): void {
		unset($this->lobbyRespawnQueue[$player->getUniqueId()->toString()]);
	}
}
