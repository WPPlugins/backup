<?php

namespace JetBackup\Ajax\Calls;

if (!defined( '__JETBACKUP__')) die('Direct access is not allowed');

use JetBackup\Ajax\aAjax;
use JetBackup\Exception\AjaxException;
use JetBackup\JetBackup;
use JetBackup\Migration\Migration;
use JetBackup\UserInput\UserInput;

/**
 * Returns a migration's current state. The wizard polls this to draw itself - the DB is the source
 * of truth, so it survives a modal close / reload.
 */
class MigrationGet extends aAjax {

	private function _getId():int { return $this->getUserInput(JetBackup::ID_FIELD, 0, UserInput::UINT); }

	public function execute(): void {

		if(!$this->_getId()) throw new AjaxException("No migration id provided");

		$migration = new Migration($this->_getId());
		if(!$migration->getId()) throw new AjaxException("Invalid migration id provided");

		// catch a finished restore right on read, dont wait for the cron.
		$migration->reconcileDestReady();

		// same for a dead task (eg a backup that ended 104) - flip it to failed now so the wizard shows
		// "Try again" instead of a frozen progress bar.
		$migration->reconcileFailure();

		$this->setResponseData($migration->getDisplay());
	}
}
