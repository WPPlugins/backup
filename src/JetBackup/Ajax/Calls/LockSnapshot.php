<?php

namespace JetBackup\Ajax\Calls;

if (!defined( '__JETBACKUP__')) die('Direct access is not allowed');

use JetBackup\Ajax\aAjax;
use JetBackup\Exception\AjaxException;
use JetBackup\Exception\DBException;
use JetBackup\JetBackup;
use JetBackup\Snapshot\Snapshot;
use JetBackup\UserInput\UserInput;
use SleekDB\Exceptions\InvalidArgumentException;
use SleekDB\Exceptions\IOException;

class LockSnapshot extends aAjax {

	/**
	 * @return int
	 * @throws AjaxException
	 */
	private function _getId():int { return $this->getUserInput(JetBackup::ID_FIELD, 0, UserInput::UINT); }

	/** Lock duration in days; 0 = unlimited (never auto-unlocks). Only used when locking. */
	private function _getDays():int { return $this->getUserInput('days', 0, UserInput::UINT); }


	/**
	 * @return void
	 * @throws AjaxException
	 * @throws IOException
	 * @throws InvalidArgumentException
	 * @throws DBException
	 */
	public function execute(): void {

		if(!$this->_getId()) throw new AjaxException("No backup id provided");

		$snap = new Snapshot($this->_getId());
		if(!$snap->getId()) throw new AjaxException("Invalid backup id provided");
		if($snap->getDeleted()) throw new AjaxException("Snapshot is marked for deletion");

		// Explicit lock intent: 1 = lock (or just re-apply the TTL on an already-locked backup),
		// 0 = unlock. If omitted (legacy CLI "lockSnapshot --id=5"), fall back to toggling. Read as
		// INT so both a JSON number 1 and a string "1" parse (STRING would drop a numeric value).
		$lockInput = $this->getUserInput('lock', -1, UserInput::INT);
		$willLock = ($lockInput < 0) ? ! $snap->isLocked() : ($lockInput === 1);

		$snap->setLocked($willLock);
		// On lock, (re)apply the requested TTL (0 days = unlimited). On unlock, clear any TTL.
		$days = $this->_getDays();
		$snap->setLockedTTL($willLock && $days > 0 ? time() + ($days * 86400) : 0);
		$snap->save();

		$this->setResponseMessage('Backup snapshot ' . ($snap->isLocked() ? 'Locked' : 'Unlocked'));
		$this->setResponseData($this->isCLI() ? $snap->getDisplayCLI() : $snap->getDisplay());
	}
}