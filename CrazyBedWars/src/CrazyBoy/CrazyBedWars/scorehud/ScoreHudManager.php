<?php

declare(strict_types=1);

namespace CrazyBoy\CrazyBedWars\scorehud;

use CrazyBoy\CrazyBedWars\arena\Arena;
use CrazyBoy\CrazyBedWars\arena\Generator;
use CrazyBoy\CrazyBedWars\CrazyBedWars;
use Ifera\ScoreHud\event\PlayerTagUpdateEvent;
use Ifera\ScoreHud\event\TagsResolveEvent;
use Ifera\ScoreHud\scoreboard\ScoreTag;
use Ifera\ScoreHud\ScoreHud;
use Ifera\ScoreHud\ScoreHudSettings;
use Ifera\ScoreHud\session\PlayerManager;
use pocketmine\event\Listener;
use pocketmine\event\player\PlayerQuitEvent;
use pocketmine\player\Player;

class ScoreHudManager implements Listener {

	private const STATUS_TAGS = [
		"red" => "bedwars.r_status",
		"blue" => "bedwars.b_status",
		"green" => "bedwars.g_status",
		"yellow" => "bedwars.y_status",
		"aqua" => "bedwars.a_status",
		"white" => "bedwars.w_status",
		"pink" => "bedwars.p_status",
		"gray" => "bedwars.gr_status",
	];

	public const BOARD_DEFAULT = "default";
	public const BOARD_LOBBY = "bw_lobby";
	public const BOARD_WAITING = "bw_waiting";
	public const BOARD_INGAME = "bw_ingame";
	public const MAX_TEAM_LINES = 8;

	private CrazyBedWars $plugin;
	private ?bool $enabled = null;
	private array $cache = [];
	private array $boards = [];

	public function __construct(CrazyBedWars $plugin) {
		$this->plugin = $plugin;
	}

	public function isEnabled(): bool {
		if ($this->enabled === null) {
			$this->enabled = (bool) $this->plugin->getConfig()->get("scorehud", true)
				&& class_exists(ScoreHud::class)
				&& $this->plugin->getServer()->getPluginManager()->getPlugin("ScoreHud") !== null;
		}

		return $this->enabled;
	}

	public function handleTagsResolve(TagsResolveEvent $event): void {
		if (!$this->isEnabled()) {
			return;
		}

		$player = $event->getPlayer();
		$tag = $event->getTag();
		$value = $this->buildTags($player)[$tag->getName()] ?? null;

		if ($value === null) {
			return;
		}

		$tag->setValue($value);
		$this->cache[$player->getUniqueId()->toString()][$tag->getName()] = $value;
	}

	public function onQuit(PlayerQuitEvent $event): void {
		$uuid = $event->getPlayer()->getUniqueId()->toString();
		unset($this->cache[$uuid], $this->boards[$uuid]);
	}

	public function update(Player $player, bool $force = false): void {
		if (!$this->isEnabled()) {
			return;
		}

		$this->applyBoard($player);

		$uuid = $player->getUniqueId()->toString();
		foreach ($this->buildTags($player) as $name => $value) {
			if (!$force && ($this->cache[$uuid][$name] ?? null) === $value) {
				continue;
			}

			$this->cache[$uuid][$name] = $value;
			(new PlayerTagUpdateEvent($player, new ScoreTag($name, $value)))->call();
		}
	}

	public function updateAll(): void {
		if (!$this->isEnabled()) {
			return;
		}

		foreach ($this->plugin->getServer()->getOnlinePlayers() as $player) {
			$this->update($player);
		}
	}

	public function refreshBoard(Player $player): void {
		if (!$this->isEnabled()) {
			return;
		}

		unset($this->boards[$player->getUniqueId()->toString()]);
		$this->applyBoard($player);
	}

	private function applyBoard(Player $player): void {
		$uuid = $player->getUniqueId()->toString();
		$desired = $this->desiredBoard($player);

		if (($this->boards[$uuid] ?? self::BOARD_DEFAULT) === $desired) {
			return;
		}

		$this->boards[$uuid] = $desired;

		try {
			$session = PlayerManager::get($player);
			if ($session === null) {
				return;
			}

			$session->handle($desired === self::BOARD_DEFAULT ? $player->getWorld()->getFolderName() : $desired, true);
		} catch (\Throwable $e) {
			$this->plugin->getLogger()->error("ScoreHud board switch failed: " . $e->getMessage());
		}
	}

	private function desiredBoard(Player $player): string {
		$arena = $this->plugin->getArenaManager()->getArenaByPlayer($player);
		if ($arena === null) {
			return self::BOARD_LOBBY;
		}

		if ($arena->getState() !== Arena::STATE_IN_GAME) {
			return self::BOARD_WAITING;
		}

		$board = self::BOARD_INGAME . "_" . $this->teamLineCount($arena);
		if (ScoreHudSettings::worldExists($board)) {
			return $board;
		}

		return self::BOARD_INGAME;
	}

	private function buildTags(Player $player): array {
		$lang = $this->plugin->getLang();
		$arena = $this->plugin->getArenaManager()->getArenaByPlayer($player);
		$team = $arena?->getTeamByPlayer($player);
		$stats = $this->plugin->getStats()->get($player);

		$tags = [
			"bedwars.arena" => $arena === null ? $lang->get("scorehud.lobby") : $arena->getName(),
			"bedwars.mode" => $arena === null ? $lang->get("scorehud.none") : $lang->get($arena->getMode()->getLabelKey()),
			"bedwars.state" => $this->stateValue($arena),
			"bedwars.players" => $arena === null
				? $lang->get("scorehud.players-empty")
				: $lang->get("scorehud.players", ["current" => $arena->getPlayerCount(), "max" => $arena->getMaxPlayers()]),
			"bedwars.team" => $team === null ? $lang->get("scorehud.none") : $team->getDisplayName(),
			"bedwars.bed" => $team === null
				? $lang->get("scorehud.none")
				: ($team->isBedAlive() ? $lang->get("scorehud.alive") : $lang->get("scorehud.destroyed")),
			"bedwars.kills" => (string) ($arena === null ? 0 : $arena->getKills($player)),
			"bedwars.final_kills" => (string) ($arena === null ? 0 : $arena->getFinalKills($player)),
			"bedwars.beds" => (string) ($arena === null ? 0 : $arena->getBedsBroken($player)),
			"bedwars.wins" => (string) $stats["wins"],
			"bedwars.total_kills" => (string) $stats["kills"],
			"bedwars.total_beds" => (string) $stats["beds_broken"],
			"bedwars.games" => (string) $stats["games_played"],
			"bedwars.date" => date("d/m/Y"),
			"bedwars.next_diamond" => $this->nextGenerator($arena, Generator::TYPE_DIAMOND),
			"bedwars.next_emerald" => $this->nextGenerator($arena, Generator::TYPE_EMERALD),
		];

		foreach (self::STATUS_TAGS as $teamKey => $tagName) {
			$tags[$tagName] = $this->bedStatus($arena, $teamKey);
		}

		$index = 0;
		foreach ($arena === null ? [] : $arena->getActiveTeams() as $team) {
			$index++;
			if ($index > self::MAX_TEAM_LINES) {
				break;
			}

			$tags["bedwars.t" . $index . "_name"] = $team->getDisplayName() . " ";
			$tags["bedwars.t" . $index . "_status"] = $team->isBedAlive()
				? $lang->get("scorehud.check")
				: "§c" . $team->count();
		}

		for ($slot = $index + 1; $slot <= self::MAX_TEAM_LINES; $slot++) {
			$tags["bedwars.t" . $slot . "_name"] = "";
			$tags["bedwars.t" . $slot . "_status"] = "";
		}

		return $tags;
	}

	private function stateValue(?Arena $arena): string {
		$lang = $this->plugin->getLang();
		if ($arena === null) {
			return $lang->get("scorehud.waiting");
		}

		return match ($arena->getState()) {
			Arena::STATE_STARTING => $lang->get("scorehud.starting", ["time" => $arena->getCountdown()]),
			Arena::STATE_IN_GAME => $lang->get("scorehud.ingame", ["time" => $this->formatTime($arena->getElapsed())]),
			Arena::STATE_RESTARTING => $lang->get("scorehud.restarting"),
			default => $lang->get("scorehud.waiting"),
		};
	}

	private function teamLineCount(Arena $arena): int {
		$count = count($arena->getActiveTeams());

		return max(1, min(self::MAX_TEAM_LINES, $count));
	}

	private function bedStatus(?Arena $arena, string $teamKey): string {
		$lang = $this->plugin->getLang();
		$team = $arena?->getTeam($teamKey);
		if ($team === null) {
			return $lang->get("scorehud.cross");
		}

		return $team->isBedAlive() ? $lang->get("scorehud.check") : $lang->get("scorehud.cross");
	}

	private function nextGenerator(?Arena $arena, string $type): string {
		$lang = $this->plugin->getLang();
		if ($arena === null || $arena->getState() !== Arena::STATE_IN_GAME) {
			return $lang->get("scorehud.no-timer");
		}

		$best = null;
		foreach ($arena->getGenerators() as $generator) {
			if ($generator->getType() !== $type) {
				continue;
			}

			$seconds = $generator->getRemainingSeconds();
			if ($best === null || $seconds < $best) {
				$best = $seconds;
			}
		}

		return $best === null ? $lang->get("scorehud.no-timer") : $this->formatTime($best);
	}

	private function formatTime(int $seconds): string {
		return sprintf("%02d:%02d", intdiv($seconds, 60), $seconds % 60);
	}
}
