<?php

namespace JetBackup\Ajax\Calls;

if (!defined( '__JETBACKUP__')) die('Direct access is not allowed');

use JetBackup\Ajax\aAjax;
use JetBackup\Destination\Destination;
use JetBackup\Encryption\Crypt;
use JetBackup\Exception\AjaxException;
use JetBackup\JetBackup;
use JetBackup\Snapshot\Snapshot;
use JetBackup\UserInput\UserInput;

/**
 * Encrypts one destination's details under a user passphrase (PBKDF2-derived key) and
 * returns the portable "migration code" token. The passphrase is never returned or stored.
 * Token envelope: MAGIC "." base64(salt) "." Crypt::encrypt(payload, derivedKey)
 */
class ExportDestinationToken extends aAjax {

	const PAYLOAD_VERSION = 1;   // destination-only code
	const PAYLOAD_VERSION_BACKUP = 2;   // destination + specific migration backup reference
	const PAYLOAD_MAGIC   = 'JBMIG';

	const ENVELOPE_MAGIC    = 'JBM1';
	const PBKDF2_ITERATIONS = 600000;   // OWASP 2023 guidance for PBKDF2-HMAC-SHA256
	const PBKDF2_KEYLEN     = 32;
	const SALT_LENGTH       = 16;
	const MIN_PASSPHRASE    = 12;

	const NON_MIGRATABLE = ['Local', 'Imported'];

	public static function deriveKey(string $passphrase, string $salt): string {
		return hash_pbkdf2('sha256', $passphrase, $salt, self::PBKDF2_ITERATIONS, self::PBKDF2_KEYLEN, true);
	}

	private function _getId():int { return $this->getUserInput(JetBackup::ID_FIELD, 0, UserInput::UINT); }

	private function _getSnapshotId():int { return $this->getUserInput('snapshot_id', 0, UserInput::UINT); }

	private function _getPassphrase():string { return trim($this->getUserInput('passphrase', '', UserInput::STRING)); }

	public function execute(): void {

		if(!$this->_getId()) throw new AjaxException("No destination id provided");

		$passphrase = $this->_getPassphrase();
		if(strlen($passphrase) < self::MIN_PASSPHRASE)
			throw new AjaxException("The passphrase must be at least %s characters", [self::MIN_PASSPHRASE]);

		$destination = new Destination($this->_getId());
		if(!$destination->getId()) throw new AjaxException("Invalid destination id \"%s\" provided", [$this->_getId()]);

		if(in_array($destination->getType(), self::NON_MIGRATABLE))
			throw new AjaxException("A \"%s\" destination can't be migrated to another host", [$destination->getType()]);

		$options = $destination->getDecryptedOptions();

		$data = [
			'magic'      => self::PAYLOAD_MAGIC,
			'v'          => self::PAYLOAD_VERSION,
			'type'       => $destination->getType(),
			'name'       => $destination->getName(),
			'path'       => $destination->getPath(),
			'chunk_size' => $destination->getChunkSize(),
			'options'    => $options ? json_decode($options) : new \stdClass(),
		];

		// Optional: embed the exact backup this migration produced so the destination host knows
		// precisely which snapshot to restore (matched cross-host by name + job_identifier).
		$snapshotId = $this->_getSnapshotId();
		if($snapshotId) {
			$snapshot = new Snapshot($snapshotId);
			if(!$snapshot->getId()) throw new AjaxException("Invalid snapshot id \"%s\" provided", [$snapshotId]);
			$data['v'] = self::PAYLOAD_VERSION_BACKUP;
			$data['backup'] = [
				'name'          => $snapshot->getName(),
				'created'       => $snapshot->getCreated(),
				'contains'      => $snapshot->getContains(),
				'job_identifier'=> $snapshot->getJobIdentifier(),
				'site_url'      => (string) $snapshot->getParam(Snapshot::PARAM_SITE_URL, ''),
			];
		}

		$payload = json_encode($data);

		$salt = random_bytes(self::SALT_LENGTH);
		$key = self::deriveKey($passphrase, $salt);
		$token = self::ENVELOPE_MAGIC . '.' . base64_encode($salt) . '.' . Crypt::encrypt($payload, $key);

		$this->setResponseMessage('Success');
		$this->setResponseData(['token' => $token]);
	}
}
