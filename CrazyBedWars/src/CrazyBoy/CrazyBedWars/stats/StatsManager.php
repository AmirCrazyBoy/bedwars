<?php

declare(strict_types=1);

namespace CrazyBoy\CrazyBedWars\stats;

use pocketmine\player\Player;
use pocketmine\plugin\PluginBase;

class StatsManager {

	private const COLUMNS = [
		"wins", "losses", "kills", "final_kills", "deaths", "final_deaths", "beds_broken", "games_played",
	];

	private const DEFAULTS = [
		"wins" => 0,
		"losses" => 0,
		"kills" => 0,
		"final_kills" => 0,
		"deaths" => 0,
		"final_deaths" => 0,
		"beds_broken" => 0,
		"games_played" => 0,
	];

	private ?\SQLite3 $db = null;
	private array $wins = [];
	private array $rows = [];

	public function __construct(PluginBase $plugin) {
		if (!(bool) $plugin->getConfig()->get("stats", true)) {
			return;
		}

		try {
			$this->db = new \SQLite3($plugin->getDataFolder() . "stats.db");
			$this->db->enableExceptions(true);
			$this->db->exec("PRAGMA journal_mode = WAL");
			$this->db->exec("PRAGMA busy_timeout = 5000");
			$this->db->exec("CREATE TABLE IF NOT EXISTS stats (
				uuid TEXT PRIMARY KEY,
				name TEXT NOT NULL DEFAULT '',
				wins INTEGER NOT NULL DEFAULT 0,
				losses INTEGER NOT NULL DEFAULT 0,
				kills INTEGER NOT NULL DEFAULT 0,
				final_kills INTEGER NOT NULL DEFAULT 0,
				deaths INTEGER NOT NULL DEFAULT 0,
				final_deaths INTEGER NOT NULL DEFAULT 0,
				beds_broken INTEGER NOT NULL DEFAULT 0,
				games_played INTEGER NOT NULL DEFAULT 0
			)");
		} catch (\Throwable $e) {
			$plugin->getLogger()->error("Stats database unavailable: " . $e->getMessage());
			$this->db = null;
		}
	}

	public function isEnabled(): bool {
		return $this->db !== null;
	}

	public function get(Player $player): array {
		return $this->getByUuid($player->getUniqueId()->toString());
	}

	public function getByUuid(string $uuid): array {
		$stats = self::DEFAULTS;
		if ($this->db === null) {
			return $stats;
		}

		if (isset($this->rows[$uuid])) {
			return $this->rows[$uuid];
		}

		$statement = $this->db->prepare("SELECT * FROM stats WHERE uuid = :uuid");
		$statement->bindValue(":uuid", $uuid, SQLITE3_TEXT);
		$result = $statement->execute();
		if (!$result instanceof \SQLite3Result) {
			return $stats;
		}

		$row = $result->fetchArray(SQLITE3_ASSOC);
		$result->finalize();
		if (!is_array($row)) {
			return $stats;
		}

		foreach ($stats as $column => $value) {
			$stats[$column] = (int) ($row[$column] ?? 0);
		}
		$stats["name"] = (string) ($row["name"] ?? "");
		$this->wins[$uuid] = $stats["wins"];
		$this->rows[$uuid] = $stats;

		return $stats;
	}

	public function getWins(string $uuid): int {
		if (isset($this->wins[$uuid])) {
			return $this->wins[$uuid];
		}

		return $this->getByUuid($uuid)["wins"];
	}

	public function getTop(string $column, int $limit = 10): array {
		if ($this->db === null || !in_array($column, self::COLUMNS, true)) {
			return [];
		}

		$statement = $this->db->prepare("SELECT name, " . $column . " AS value FROM stats ORDER BY " . $column . " DESC, name ASC LIMIT :limit");
		$statement->bindValue(":limit", max(1, $limit), SQLITE3_INTEGER);
		$result = $statement->execute();
		if (!$result instanceof \SQLite3Result) {
			return [];
		}

		$rows = [];
		while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
			$rows[] = ["name" => (string) $row["name"], "value" => (int) $row["value"]];
		}
		$result->finalize();

		return $rows;
	}

	public function addWin(Player $player): void {
		$this->increment($player, "wins");
		unset($this->wins[$player->getUniqueId()->toString()]);
	}

	public function addLoss(Player $player): void {
		$this->increment($player, "losses");
	}

	public function addKill(Player $player): void {
		$this->increment($player, "kills");
	}

	public function addFinalKill(Player $player): void {
		$this->increment($player, "final_kills");
	}

	public function addDeath(Player $player): void {
		$this->increment($player, "deaths");
	}

	public function addFinalDeath(Player $player): void {
		$this->increment($player, "final_deaths");
	}

	public function addBedBroken(Player $player): void {
		$this->increment($player, "beds_broken");
	}

	public function addGamePlayed(Player $player): void {
		$this->increment($player, "games_played");
	}

	public function close(): void {
		if ($this->db === null) {
			return;
		}

		$this->rows = [];
		$this->wins = [];
		$this->db->exec("PRAGMA wal_checkpoint(TRUNCATE)");
		$this->db->close();
		$this->db = null;
	}

	private function increment(Player $player, string $column): void {
		if ($this->db === null || !in_array($column, self::COLUMNS, true)) {
			return;
		}

		$statement = $this->db->prepare(
			"INSERT INTO stats (uuid, name, " . $column . ") VALUES (:uuid, :name, 1)
			ON CONFLICT(uuid) DO UPDATE SET name = excluded.name, " . $column . " = " . $column . " + 1"
		);
		$statement->bindValue(":uuid", $player->getUniqueId()->toString(), SQLITE3_TEXT);
		$statement->bindValue(":name", $player->getName(), SQLITE3_TEXT);
		$result = $statement->execute();
		if ($result instanceof \SQLite3Result) {
			$result->finalize();
		}

		$uuid = $player->getUniqueId()->toString();
		unset($this->rows[$uuid], $this->wins[$uuid]);
	}
}
