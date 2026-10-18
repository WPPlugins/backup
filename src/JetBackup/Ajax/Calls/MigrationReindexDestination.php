<?php

namespace JetBackup\Ajax\Calls;

if (!defined( '__JETBACKUP__')) die('Direct access is not allowed');

use JetBackup\Ajax\aAjax;
use JetBackup\Alert\Alert;
use JetBackup\Destination\Destination;
use JetBackup\Exception\AjaxException;
use JetBackup\JetBackup;
use JetBackup\Queue\Queue;
use JetBackup\Queue\QueueItem;
use JetBackup\Queue\QueueItemReindex;
use JetBackup\UserInput\UserInput;

/**
 * Reindexes a destination in forced cross-domain mode so a migration can see another host's backups,
 * without touching the global RESTORE_ALLOW_CROSS_DOMAIN setting.
 */
class MigrationReindexDestination extends aAjax {

	private function _getId():int { return $this->getUserInput(JetBackup::ID_FIELD, 0, UserInput::UINT); }

	private static function _findActiveReindex(int $destinationId): ?QueueItem {
		$row = QueueItem::query()
			->where([ QueueItem::TYPE, '=', Queue::QUEUE_TYPE_REINDEX ])
			->where([ QueueItem::ITEM_ID, '=', $destinationId ])
			->where([ QueueItem::STATUS, '<', Queue::STATUS_DONE ])
			->getQuery()->first();
		if (!$row || empty($row[JetBackup::ID_FIELD])) return null;
		return new QueueItem($row[JetBackup::ID_FIELD]);
	}

	public function execute(): void {

		if(!$this->_getId()) throw new AjaxException("No destination id provided");

		$destination = new Destination($this->_getId());
		if(!$destination->getId()) throw new AjaxException("Invalid destination id \"%s\" provided", [$this->_getId()]);

		// dest auto-reindexes on create/import. if that one's still queued: reuse it if its already
		// cross-domain, otherwise abort it so addToQueue() dosnt fail with "Already in queue".
		$existing = self::_findActiveReindex($destination->getId());
		if ($existing) {
			$itemData = $existing->getItemData();
			if ($itemData instanceof QueueItemReindex && $itemData->isCrossDomain()) {
				$this->setResponseMessage('Reindex already running');
				$this->setResponseData(['_id' => $destination->getId()]);
				return;
			}
			$existing->abort();   // clears the "Already in queue" guard
		}

		$destination->addToQueue(true);

		// note the cross-domain bypass
		$user = function_exists('wp_get_current_user') ? wp_get_current_user() : null;
		$who  = ($user && !empty($user->user_login)) ? $user->user_login : 'an administrator';
		Alert::add(
			'Cross-domain migration',
			sprintf('Destination "%s" (#%d) was reindexed in cross-domain mode for a website migration by %s. The global cross-domain restore setting was left unchanged.',
				$destination->getName(), $destination->getId(), $who),
			Alert::LEVEL_INFORMATION
		);

		$this->setResponseMessage('Success');
		$this->setResponseData(['_id' => $destination->getId()]);
	}
}
