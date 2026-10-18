<?php

namespace JetBackup\Ajax\Calls;

if (!defined( '__JETBACKUP__')) die('Direct access is not allowed');

use JetBackup\Ajax\aAjax;
use JetBackup\Destination\Destination;
use JetBackup\Encryption\Crypt;
use JetBackup\Exception\AjaxException;
use JetBackup\Exception\ConnectionException;
use JetBackup\Exception\RegistrationException;
use JetBackup\License\License;
use JetBackup\UserInput\UserInput;
use JetBackup\Wordpress\Helper;

/**
 * Rebuilds a destination on the new host from a migration code + passphrase: re-derives the
 * key, decrypts the details, recreates and connects the destination, then saves it.
 */
class ImportDestinationToken extends aAjax {

	// Remote destination types a migration code may recreate (Local/Imported can't be migrated).
	const ALLOWED_TYPES = ['JetStorage', 'S3', 'GoogleDrive', 'OneDrive', 'DropBox', 'Box', 'pCloud', 'FTP', 'SFTP'];

	private function _getPassphrase():string { return trim($this->getUserInput('passphrase', '', UserInput::STRING)); }

	private function _getToken():string { return trim($this->getUserInput('token', '', UserInput::STRING)); }

	/**
	 * Parse + decrypt + validate a migration code. Shared by import and preview.
	 * Returns the decoded payload object, or throws a generic AjaxException.
	 *
	 * @throws AjaxException
	 */
	public static function decodeToken(string $token, string $passphrase): object {

		if(!$passphrase || !$token) throw new AjaxException("Both the migration code and passphrase are required");

		$parts = explode('.', $token, 3);
		if(count($parts) !== 3 || $parts[0] !== ExportDestinationToken::ENVELOPE_MAGIC)
			throw new AjaxException("The migration code is invalid or malformed");

		$salt = base64_decode($parts[1], true);
		if($salt === false) throw new AjaxException("The migration code is invalid or malformed");

		$key = ExportDestinationToken::deriveKey($passphrase, $salt);

		// Wrong passphrase / corrupted code => decrypt yields an empty string or non-JSON.
		$payload = Crypt::decrypt($parts[2], $key);
		$data = $payload ? json_decode($payload) : null;

		if(!$data || !isset($data->magic) || $data->magic !== ExportDestinationToken::PAYLOAD_MAGIC)
			throw new AjaxException("Passphrase or migration code is invalid");

		if(!isset($data->v) || $data->v > ExportDestinationToken::PAYLOAD_VERSION_BACKUP)
			throw new AjaxException("This migration code was created by a newer version of JetBackup");

		if(empty($data->type) || !isset($data->options))
			throw new AjaxException("The migration code is missing required destination details");

		if(!in_array($data->type, self::ALLOWED_TYPES, true))
			throw new AjaxException("Unsupported destination type in migration code");

		return $data;
	}

	/**
	 * @throws AjaxException
	 */
	public function execute(): void {

		// Block migration for multisite.
		if(Helper::isMultisite())
			throw new AjaxException("WordPress Multisite is not supported by the Migration Wizard. Please migrate a multisite network manually.");

		$data = self::decodeToken($this->_getToken(), $this->_getPassphrase());

		$destination = new Destination();
		$destination->setType($data->type);
		$destination->setName(isset($data->name) && $data->name ? $data->name : $data->type);
		$destination->setChunkSize(isset($data->chunk_size) ? (int) $data->chunk_size : 1);
		$destination->setPath(isset($data->path) ? $data->path : '/');
		$destination->setOptions((object) $data->options);

		if(!License::isValid() && !in_array($destination->getType(), Destination::LICENSE_EXCLUDED))
			throw new AjaxException("You can't create a %s destination without a license", [$destination->getType()]);

		$destination->validateFields();

		try {
			$destination->register();
			$destination->connect();
		} catch(RegistrationException|ConnectionException $e) {
			$destination->unregister();
			throw new AjaxException("Couldn't connect the destination from the migration code: %s", [$e->getMessage()], $e->getCode(), $e);
		}

		$destination->save();

		$output = $destination->getDisplay();

		// v2 codes carry the exact backup to restore on this host. Surface it so the caller can
		// hand it to the destination migration (which then reindexes + restores that exact snapshot).
		if(isset($data->backup) && !empty($data->backup->name)) {
			$output['migration_backup'] = [
				'name'           => $data->backup->name,
				'created'        => $data->backup->created ?? 0,
				'contains'       => $data->backup->contains ?? 0,
				'job_identifier' => $data->backup->job_identifier ?? '',
				'site_url'       => $data->backup->site_url ?? '',
			];
		}

		$this->setResponseMessage('Success');
		$this->setResponseData($output);
	}
}
