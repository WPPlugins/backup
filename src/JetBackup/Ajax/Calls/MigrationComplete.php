<?php

namespace JetBackup\Ajax\Calls;

if (!defined( '__JETBACKUP__')) die('Direct access is not allowed');

use JetBackup\Ajax\aAjax;
use JetBackup\Exception\AjaxException;
use JetBackup\JetBackup;
use JetBackup\Migration\Migration;
use JetBackup\UserInput\UserInput;

/**
 * Marks a source migration completed - called once the code is generated so we can close it off.
 */
class MigrationComplete extends aAjax {

	private function _getId():int { return $this->getUserInput(JetBackup::ID_FIELD, 0, UserInput::UINT); }

	public function execute(): void {

		if(!$this->_getId()) throw new AjaxException("No migration id provided");

		$migration = new Migration($this->_getId());
		if(!$migration->getId()) throw new AjaxException("Invalid migration id provided");

		$migration->complete();

		$this->setResponseMessage('Success');
		$this->setResponseData($migration->getDisplay());
	}
}
