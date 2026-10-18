<?php

namespace JetBackup\Ajax\Calls;

if (!defined( '__JETBACKUP__')) die('Direct access is not allowed');

use JetBackup\Ajax\aAjax;
use JetBackup\Destination\Destination;
use JetBackup\Exception\AjaxException;
use JetBackup\UserInput\UserInput;

/**
 * Decrypts a migration code and returns a masked summary of what it would create, WITHOUT
 * connecting or saving anything — so the admin can confirm the destination before committing.
 * Secret option fields (keys, tokens, passwords) are never returned; they're shown as ****.
 */
class PreviewDestinationToken extends aAjax {

	private function _getPassphrase():string { return trim($this->getUserInput('passphrase', '', UserInput::STRING)); }

	private function _getToken():string { return trim($this->getUserInput('token', '', UserInput::STRING)); }

	private static function humanize(string $key): string {
		return ucwords(str_replace(['_', '-'], ' ', $key));
	}

	/**
	 * @throws AjaxException
	 */
	public function execute(): void {

		$data = ImportDestinationToken::decodeToken($this->_getToken(), $this->_getPassphrase());

		// Build a temp destination only to resolve the vendor's protected (secret) field list.
		$destination = new Destination();
		$destination->setType($data->type);
		$destination->setOptions((object) $data->options);
		$protected = $destination->protectedFields();

		$summary = [
			['label' => 'Type',             'value' => $data->type, 'secret' => false],
			['label' => 'Backup directory', 'value' => isset($data->path) ? $data->path : '/', 'secret' => false],
		];

		foreach((array) $data->options as $key => $value) {
			if($value === null || $value === '' || is_array($value) || is_object($value)) continue;
			$isSecret = in_array($key, $protected, true);
			if($isSecret) $display = '********';
			else if(is_bool($value)) $display = $value ? 'Yes' : 'No';
			else $display = (string) $value;
			$summary[] = ['label' => self::humanize($key), 'value' => $display, 'secret' => $isSecret];
		}

		$this->setResponseMessage('Success');
		$this->setResponseData([
			'type'    => $data->type,
			'name'    => isset($data->name) && $data->name ? $data->name : $data->type,
			'summary' => $summary,
		]);
	}
}
