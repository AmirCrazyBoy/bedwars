<?php

declare(strict_types=1);

namespace CrazyBoy\CrazyBedWars\arena;

use CrazyBoy\CrazyBedWars\CrazyBedWars;

class WorldResetter {

	private CrazyBedWars $plugin;

	public function __construct(CrazyBedWars $plugin) {
		$this->plugin = $plugin;
	}

	public function getBackupPath(Arena $arena): string {
		return $this->plugin->getDataFolder() . "backups" . DIRECTORY_SEPARATOR . $arena->getName();
	}

	public function getWorldPath(Arena $arena): string {
		return $this->plugin->getServer()->getDataPath() . "worlds" . DIRECTORY_SEPARATOR . $arena->getWorld()->getFolderName();
	}

	public function hasBackup(Arena $arena): bool {
		return is_dir($this->getBackupPath($arena));
	}

	public function saveBackup(Arena $arena): bool {
		$folder = $arena->getWorld()->getFolderName();
		$worldManager = $this->plugin->getServer()->getWorldManager();
		$default = $worldManager->getDefaultWorld();

		if ($default !== null && $default->getFolderName() === $folder) {
			$this->plugin->getLogger()->warning("Refusing to back up arena " . $arena->getName() . ": it is the default world.");
			return false;
		}

		$backup = $this->getBackupPath($arena);
		if (is_dir($backup) && !$this->deleteDirectory($backup)) {
			return false;
		}

		if (!is_dir($backup) && !mkdir($backup, 0777, true) && !is_dir($backup)) {
			return false;
		}

		$arena->restoreWorldState();

		$world = $arena->getWorld();
		$loaded = $world->isLoaded();
		if ($loaded && !$this->unload($arena, $folder)) {
			return false;
		}

		$copied = $this->copyDirectory($this->getWorldPath($arena), $backup);

		if ($loaded) {
			$this->reload($arena, $folder);
		}

		return $copied;
	}

	public function restore(Arena $arena): bool {
		if (!$this->hasBackup($arena)) {
			return false;
		}

		$folder = $arena->getWorld()->getFolderName();
		if (!$arena->getWorld()->isLoaded()) {
			return false;
		}

		if (!$this->unload($arena, $folder)) {
			return false;
		}

		$path = $this->getWorldPath($arena);
		if (is_dir($path) && !$this->deleteDirectory($path)) {
			$this->reload($arena, $folder);
			return false;
		}

		if (!$this->copyDirectory($this->getBackupPath($arena), $path)) {
			$this->reload($arena, $folder);
			return false;
		}

		$this->reload($arena, $folder);

		return $arena->getWorld()->isLoaded();
	}

	private function unload(Arena $arena, string $folder): bool {
		$worldManager = $this->plugin->getServer()->getWorldManager();
		$world = $arena->getWorld();
		$default = $worldManager->getDefaultWorld();

		if ($default !== null && $default->getFolderName() === $folder) {
			$this->plugin->getLogger()->warning("Refusing to unload arena " . $arena->getName() . ": it is the default world.");
			return false;
		}

		if ($default !== null) {
			$spawn = $default->getSpawnLocation();
			foreach ($world->getPlayers() as $player) {
				$player->teleport($spawn);
			}
		}

		if (!$worldManager->unloadWorld($world)) {
			$this->plugin->getLogger()->warning("Could not unload world " . $folder . " for arena " . $arena->getName() . ".");
			return false;
		}

		return true;
	}

	private function reload(Arena $arena, string $folder): void {
		$worldManager = $this->plugin->getServer()->getWorldManager();
		$worldManager->loadWorld($folder);

		$world = $worldManager->getWorldByName($folder);
		if ($world !== null) {
			$arena->setWorld($world);
		}
	}

	private function copyDirectory(string $source, string $target): bool {
		if (!is_dir($source)) {
			return false;
		}

		if (!is_dir($target) && !mkdir($target, 0777, true) && !is_dir($target)) {
			return false;
		}

		$entries = scandir($source);
		if ($entries === false) {
			return false;
		}

		foreach ($entries as $entry) {
			if ($entry === "." || $entry === "..") {
				continue;
			}

			$from = $source . DIRECTORY_SEPARATOR . $entry;
			$to = $target . DIRECTORY_SEPARATOR . $entry;

			if (is_dir($from)) {
				if (!$this->copyDirectory($from, $to)) {
					return false;
				}
				continue;
			}

			if (!copy($from, $to)) {
				return false;
			}
		}

		return true;
	}

	private function deleteDirectory(string $path): bool {
		if (!is_dir($path)) {
			return true;
		}

		$entries = scandir($path);
		if ($entries === false) {
			return false;
		}

		foreach ($entries as $entry) {
			if ($entry === "." || $entry === "..") {
				continue;
			}

			$target = $path . DIRECTORY_SEPARATOR . $entry;
			if (is_dir($target)) {
				if (!$this->deleteDirectory($target)) {
					return false;
				}
				continue;
			}

			if (!unlink($target)) {
				return false;
			}
		}

		return rmdir($path);
	}
}
