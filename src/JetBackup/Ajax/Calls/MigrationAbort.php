<?php

namespace JetBackup\Ajax\Calls;

if (!defined( '__JETBACKUP__')) die('Direct access is not allowed');

use JetBackup\Ajax\aAjax;
use JetBackup\Exception\AjaxException;
use JetBackup\JetBackup;
use JetBackup\Migration\Migration;
use JetBackup\UserInput\UserInput;

/**
 * Cancels a migration - aborts its current/last queue item and marks it aborted so the wizard can
 * start fresh. Used by "Cancel migration" and by retry (to clear an old attempt's leftover item).
 */
class MigrationAbort extends aAjax {

	private function _getId():int { return $this->getUserInput(JetBackup::ID_FIELD, 0, UserInput::UINT); }

	public function execute(): void {

		if(!$this->_getId()) throw new AjaxException("No migration id provided");

		$migration = new Migration($this->_getId());
		if(!$migration->getId()) throw new AjaxException("Invalid migration id provided");

		$migration->abort();

		$this->setResponseMessage('Success');
		$this->setResponseData($migration->getDisplay());
	}
}
