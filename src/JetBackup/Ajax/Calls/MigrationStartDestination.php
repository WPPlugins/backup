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

/**
 * Starts (or resumes) a destination-side migration after a code was imported. Gets the imported
 * destination + the exact backup from the code, then the backend reindexes (cross-domain), finds
 * that backup and preps the restore up to "ready to complete". Runs on the cron so it survives the
 * modal closing.
 */
class MigrationStartDestination extends aAjax {

	private function _getDestinationId():int { return $this->getUserInput(JetBackup::ID_FIELD, 0, UserInput::UINT); }
	private function _getSnapshotName():string { return trim($this->getUserInput('snapshot_name', '', UserInput::STRING)); }
	private function _getJobIdentifier():string { return trim($this->getUserInput('job_identifier', '', UserInput::STRING)); }
	private function _getSiteUrl():string { return trim($this->getUserInput('site_url', '', UserInput::STRING)); }

	public function execute(): void {

		// Block migration for multisite.
		if(Helper::isMultisite())
			throw new AjaxException("WordPress Multisite is not supported by the Migration Wizard. Please migrate a multisite network manually.");

		$destinationId = $this->_getDestinationId();
		if(!$destinationId) throw new AjaxException("No destination id provided");

		$destination = new Destination($destinationId);
		if(!$destination->getId()) throw new AjaxException("Invalid destination id \"%s\" provided", [$destinationId]);

		$snapshotName = $this->_getSnapshotName();
		if(!$snapshotName) throw new AjaxException("No migration backup reference provided");

		// resume the running/ready one for this destination.
		$existing = Migration::findActiveDestinationForDestination($destinationId);
		if($existing) {
			$this->setResponseMessage('Migration already in progress');
			$this->setResponseData($existing->getDisplay());
			return;
		}

		$migration = new Migration();
		$migration->setRole(Migration::ROLE_DESTINATION);
		$migration->setStatus(Migration::STATUS_RUNNING);
		$migration->setStage(Migration::STAGE_DEST_REINDEX);
		$migration->setDestinationId($destinationId);
		$migration->setSnapshotName($snapshotName);
		if($this->_getJobIdentifier()) $migration->setJobIdentifier($this->_getJobIdentifier());
		if($this->_getSiteUrl()) $migration->setBackupSiteUrl($this->_getSiteUrl());
		$migration->setMessage('Starting migration...');
		$migration->save();

		// kick the first stage now so we dont wait a whole tick.
		$migration->advance();

		$this->setResponseMessage('Success');
		$this->setResponseData($migration->getDisplay());
	}
}
