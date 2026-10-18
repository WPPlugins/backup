<?php

namespace JetBackup\Ajax\Calls;

if (!defined( '__JETBACKUP__')) die('Direct access is not allowed');

use JetBackup\Ajax\aAjax;
use JetBackup\Destination\Destination;
use JetBackup\Exception\AjaxException;
use JetBackup\JetBackup;
use JetBackup\Migration\Migration;
use JetBackup\UserInput\UserInput;
use JetBackup\Wordpress\Helper;
use JetBackup\Wordpress\Wordpress;

/**
 * Starts (or resumes) a source-side migration for a destination. The backend then drives it on the
 * cron (reindex -> backup -> ready), so it keeps going even if the wizard is closed.
 */
class MigrationStart extends aAjax {

	const NON_MIGRATABLE = ['Local', 'Imported'];

	private function _getDestinationId():int { return $this->getUserInput(JetBackup::ID_FIELD, 0, UserInput::UINT); }

	/** A fresh destination was just reindexed on create, so skip our own reindex. */
	private function _skipReindex():bool { return (bool) $this->getUserInput('skip_reindex', 0, UserInput::UINT); }

	public function execute(): void {

		// Block migration for multisite.
		if(Helper::isMultisite())
			throw new AjaxException("WordPress Multisite is not supported by the Migration Wizard. Please migrate a multisite network manually.");

		$destinationId = $this->_getDestinationId();
		if(!$destinationId) throw new AjaxException("No destination id provided");

		$destination = new Destination($destinationId);
		if(!$destination->getId()) throw new AjaxException("Invalid destination id \"%s\" provided", [$destinationId]);

		if(in_array($destination->getType(), self::NON_MIGRATABLE))
			throw new AjaxException("A \"%s\" destination can't be used for a migration", [$destination->getType()]);

		// resume the running/ready one for this destination instead of making a duplicate.
		$existing = Migration::findActiveSource();
		if($existing) {
			$this->setResponseMessage('Migration already in progress');
			$this->setResponseData($existing->getDisplay());
			return;
		}

		$migration = new Migration();
		$migration->setRole(Migration::ROLE_SOURCE);
		$migration->setStatus(Migration::STATUS_RUNNING);
		// just-created dest was already reindexed -> jump to backup. an existing one might be stale so reindex first.
		$migration->setStage($this->_skipReindex() ? Migration::STAGE_BACKUP : Migration::STAGE_REINDEX);
		$migration->setSourceSiteUrl(Wordpress::getSiteURL());
		$migration->setDestinationId($destinationId);
		$migration->setMessage('Starting migration...');
		$migration->save();

		// kick the first stage now so we dont wait a whole tick.
		$migration->advance();

		$this->setResponseMessage('Success');
		$this->setResponseData($migration->getDisplay());
	}
}
