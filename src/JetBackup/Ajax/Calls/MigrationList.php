<?php

namespace JetBackup\Ajax\Calls;

if (!defined( '__JETBACKUP__')) die('Direct access is not allowed');

use JetBackup\Ajax\ListRecord;
use JetBackup\JetBackup;
use JetBackup\Migration\Migration;

/**
 * Lists migrations. Used to detect an in-progress migration so the UI can offer to resume it.
 */
class MigrationList extends ListRecord {

	public function execute(): void {

		$query = Migration::query();

		$output = ['migrations' => [], 'total' => count($query->getQuery()->fetch())];

		if($this->getLimit()) $query->limit($this->getLimit());
		if($this->getSkip()) $query->skip($this->getSkip());
		if($this->getSort()) $query->orderBy($this->getSort());

		$list = $query->getQuery()->fetch();

		foreach($list as $row) {
			if(empty($row[JetBackup::ID_FIELD])) continue;
			$migration = new Migration((int) $row[JetBackup::ID_FIELD]);
			// catch a finished restore on read so reopening the wizard shows completed/failed/aborted right away.
			$migration->reconcileDestReady();
			// same for a dead task (eg a backup that ended 104): flip a stuck migration to failed so
			// resume/retry sees the real state.
			$migration->reconcileFailure();
			$output['migrations'][] = $migration->getDisplay();
		}

		$this->setResponseData($output);
	}
}
