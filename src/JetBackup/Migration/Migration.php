<?php

namespace JetBackup\Migration;

use JetBackup\BackupJob\BackupJob;
use JetBackup\Data\DBObject;
use JetBackup\Data\SleekStore;
use JetBackup\Destination\Destination;
use JetBackup\Entities\Util;
use JetBackup\Exception\QueueException;
use JetBackup\JetBackup;
use JetBackup\Queue\Queue;
use JetBackup\Queue\QueueItem;
use JetBackup\Queue\QueueItemRestore;
use JetBackup\Snapshot\Snapshot;
use SleekDB\QueryBuilder;

if (!defined( '__JETBACKUP__')) die('Direct access is not allowed');

/**
 * The migration record is the source of truth for one website migration.
 *
 * The queue just runs work - the migration owns the tasks it created (by unique_id) and steps its
 * own state machine forward once per cron tick, so it keeps going even after the wizard is closed.
 */
class Migration extends DBObject {

	const COLLECTION = 'migration';

	const UNIQUE_ID       = 'unique_id';
	const ROLE            = 'role';
	const STAGE           = 'stage';
	const STATUS          = 'status';
	const SOURCE_SITE_URL = 'source_site_url';
	const DESTINATION_ID  = 'destination_id';
	const BACKUP_JOB_ID   = 'backup_job_id';
	const CURRENT_TASK_UID= 'current_task_uid';
	const TASK_UIDS       = 'task_uids';
	const SNAPSHOT_ID     = 'snapshot_id';
	const SNAPSHOT_NAME   = 'snapshot_name';
	const JOB_IDENTIFIER  = 'job_identifier';
	const BACKUP_CREATED  = 'backup_created';
	const BACKUP_CONTAINS = 'backup_contains';
	const BACKUP_SITE_URL = 'backup_site_url';
	const RESTORE_URL     = 'restore_url';
	const ERROR           = 'error';
	const MESSAGE         = 'message';
	const CREATED         = 'created';
	const UPDATED         = 'updated';

	const ROLE_SOURCE      = 'source';
	const ROLE_DESTINATION = 'destination';

	// source-role stages
	const STAGE_REINDEX = 'reindex';
	const STAGE_BACKUP  = 'backup';
	const STAGE_READY   = 'ready';

	// destination-role stages
	const STAGE_DEST_REINDEX = 'dest_reindex';
	const STAGE_DEST_RESTORE = 'dest_restore';
	const STAGE_DEST_READY   = 'dest_ready';

	const STATUS_RUNNING   = 'running';
	const STATUS_READY     = 'ready';      // source: backup done, waiting for the passphrase + code
	const STATUS_COMPLETED = 'completed';
	const STATUS_FAILED    = 'failed';
	const STATUS_ABORTED   = 'aborted';    // user canceled - lets a fresh one start (never resumed)

	// lock the migration backup so retention cant delete it before the new host restores it.
	// the daily system task unlocks it after this many days (0 = never).
	const MIGRATION_LOCK_TTL_DAYS = 1;

	public function __construct(?int $_id=null) {
		parent::__construct(self::COLLECTION);
		if($_id) $this->_loadById($_id);
	}

	public function setUniqueId(string $v):void { $this->set(self::UNIQUE_ID, $v); }
	public function getUniqueId():string { return $this->get(self::UNIQUE_ID); }

	public function setRole(string $v):void { $this->set(self::ROLE, $v); }
	public function getRole():string { return $this->get(self::ROLE); }

	public function setStage(string $v):void { $this->set(self::STAGE, $v); }
	public function getStage():string { return $this->get(self::STAGE); }

	public function setStatus(string $v):void { $this->set(self::STATUS, $v); }
	public function getStatus():string { return $this->get(self::STATUS); }

	public function setSourceSiteUrl(string $v):void { $this->set(self::SOURCE_SITE_URL, $v); }
	public function getSourceSiteUrl():string { return $this->get(self::SOURCE_SITE_URL); }

	public function setDestinationId(int $v):void { $this->set(self::DESTINATION_ID, $v); }
	public function getDestinationId():int { return (int) $this->get(self::DESTINATION_ID, 0); }

	public function setBackupJobId(int $v):void { $this->set(self::BACKUP_JOB_ID, $v); }
	public function getBackupJobId():int { return (int) $this->get(self::BACKUP_JOB_ID, 0); }

	public function setCurrentTaskUid(string $v):void { $this->set(self::CURRENT_TASK_UID, $v); }
	public function getCurrentTaskUid():string { return $this->get(self::CURRENT_TASK_UID, ''); }

	public function setTaskUids(array $v):void { $this->set(self::TASK_UIDS, array_values($v)); }
	public function getTaskUids():array { return (array) $this->get(self::TASK_UIDS, []); }

	public function setSnapshotId(int $v):void { $this->set(self::SNAPSHOT_ID, $v); }
	public function getSnapshotId():int { return (int) $this->get(self::SNAPSHOT_ID, 0); }

	public function setSnapshotName(string $v):void { $this->set(self::SNAPSHOT_NAME, $v); }
	public function getSnapshotName():string { return $this->get(self::SNAPSHOT_NAME, ''); }

	public function setJobIdentifier(string $v):void { $this->set(self::JOB_IDENTIFIER, $v); }
	public function getJobIdentifier():string { return $this->get(self::JOB_IDENTIFIER, ''); }

	public function setBackupCreated(int $v):void { $this->set(self::BACKUP_CREATED, $v); }
	public function getBackupCreated():int { return (int) $this->get(self::BACKUP_CREATED, 0); }

	public function setBackupContains(int $v):void { $this->set(self::BACKUP_CONTAINS, $v); }
	public function getBackupContains():int { return (int) $this->get(self::BACKUP_CONTAINS, 0); }

	public function setBackupSiteUrl(string $v):void { $this->set(self::BACKUP_SITE_URL, $v); }
	public function getBackupSiteUrl():string { return $this->get(self::BACKUP_SITE_URL, ''); }

	public function setRestoreUrl(string $v):void { $this->set(self::RESTORE_URL, $v); }
	public function getRestoreUrl():string { return $this->get(self::RESTORE_URL, ''); }

	public function setError(string $v):void { $this->set(self::ERROR, $v); }
	public function getError():string { return $this->get(self::ERROR, ''); }

	public function setMessage(string $v):void { $this->set(self::MESSAGE, $v); }
	public function getMessage():string { return $this->get(self::MESSAGE, ''); }

	public function setCreated(int $v):void { $this->set(self::CREATED, $v); }
	public function getCreated():int { return (int) $this->get(self::CREATED, 0); }

	public function setUpdated(int $v):void { $this->set(self::UPDATED, $v); }
	public function getUpdated():int { return (int) $this->get(self::UPDATED, 0); }

	public static function db():SleekStore { return new SleekStore(self::COLLECTION); }
	public static function query():QueryBuilder { return self::db()->createQueryBuilder(); }

	public function save():void {
		if(!$this->getUniqueId()) $this->setUniqueId(Util::generateUniqueId());
		if(!$this->getCreated())  $this->setCreated(time());
		$this->setUpdated(time());
		parent::save();
	}

	/**
	 * Step every running migration forward once, each cron tick. Each one is isolated so a bad
	 * migration cant break the whole tick.
	 */
	public static function advanceAll():void {
		try {
			$rows = self::query()->where([self::STATUS, '=', self::STATUS_RUNNING])->getQuery()->fetch();
		} catch (\Throwable $e) { $rows = []; }

		foreach($rows as $row) {
			if(empty($row[JetBackup::ID_FIELD])) continue;
			try {
				$migration = new self((int) $row[JetBackup::ID_FIELD]);
				if($migration->getId()) $migration->advance();
			} catch (\Throwable $e) {
				// keep the tick alive and retry next time. real stage failures are already saved via
				// fail() inside advance(), so a one-off error shouldnt kill the migration.
			}
		}

		// dest migrations sitting at dest_ready handed the restore off to the browser tab (status READY,
		// so advance() skips them). keep watching that restore task so we can flip to
		// completed/failed/aborted once it finishes.
		try {
			$ready = self::query()
				->where([self::ROLE, '=', self::ROLE_DESTINATION])
				->where([self::STAGE, '=', self::STAGE_DEST_READY])
				->where([self::STATUS, '=', self::STATUS_READY])
				->getQuery()->fetch();
		} catch (\Throwable $e) { $ready = []; }

		foreach($ready as $row) {
			if(empty($row[JetBackup::ID_FIELD])) continue;
			try {
				$migration = new self((int) $row[JetBackup::ID_FIELD]);
				if($migration->getId()) $migration->reconcileDestReady();
			} catch (\Throwable $e) {
				// Non-fatal: retry next tick.
			}
		}
	}

	/** Do at most one state transition for this migration. */
	public function advance():void {
		if($this->getStatus() !== self::STATUS_RUNNING) return;

		if($this->getRole() === self::ROLE_SOURCE) {
			switch($this->getStage()) {
				case self::STAGE_REINDEX: $this->_advanceReindex(); break;
				case self::STAGE_BACKUP:  $this->_advanceBackup();  break;
			}
		} else if($this->getRole() === self::ROLE_DESTINATION) {
			switch($this->getStage()) {
				case self::STAGE_DEST_REINDEX: $this->_advanceDestReindex(); break;
				case self::STAGE_DEST_RESTORE: $this->_advanceDestRestore(); break;
			}
		}
	}

	private function _advanceReindex():void {
		$uid = $this->getCurrentTaskUid();

		if(!$uid) {
			$destination = new Destination($this->getDestinationId());
			if(!$destination->getId()) { $this->fail('Destination not found'); return; }

			$uid = $this->_ensureReindex($destination);
			if(!$uid) { $this->fail('Could not start the destination reindex'); return; }

			$this->_ownTask($uid);
			$this->setMessage('Indexing the destination...');
			$this->save();
			return;
		}

		$status = $this->_taskStatus($uid);
		if($status === null) return;                                  // not in the queue yet, wait
		if($status >= Queue::STATUS_FAILED) { $this->fail('The destination reindex failed'); return; }
		if($status === Queue::STATUS_DONE || $status === Queue::STATUS_PARTIALLY) {
			$this->setStage(self::STAGE_BACKUP);
			$this->setCurrentTaskUid('');                             // next tick starts the backup
			$this->setMessage('Reindex complete.');
			$this->save();
		}
	}

	private function _advanceBackup():void {
		$uid = $this->getCurrentTaskUid();

		if(!$uid) {
			$job = $this->_findOrCreateMigrationJob();
			if(!$job) { $this->fail('Could not prepare the migration backup job'); return; }
			$this->setBackupJobId($job->getId());
			$this->setJobIdentifier($job->getIdentifier());
			$this->save();

			$item = $this->_ensureBackupRun($job);
			if(!$item) { $this->fail('Could not start the migration backup'); return; }

			$data = $item->getItemData();
			if(method_exists($data, 'getSnapshotName')) $this->setSnapshotName($data->getSnapshotName());
			$this->_ownTask($item->getUniqueId());
			$this->setMessage('Creating the migration backup...');
			$this->save();
			return;
		}

		$status = $this->_taskStatus($uid);
		if($status === null) return;
		if($status >= Queue::STATUS_FAILED) { $this->fail('The migration backup failed'); return; }
		if($status === Queue::STATUS_DONE || $status === Queue::STATUS_PARTIALLY) {
			$snapshot = $this->_locateSnapshot();
			if(!$snapshot) { $this->fail('The backup completed but its snapshot could not be located'); return; }

			$this->setSnapshotId($snapshot->getId());
			$this->setSnapshotName($snapshot->getName());
			$this->setJobIdentifier($snapshot->getJobIdentifier());
			$this->setBackupCreated($snapshot->getCreated());
			$this->setBackupContains($snapshot->getContains());
			$this->setBackupSiteUrl((string) $snapshot->getParam(Snapshot::PARAM_SITE_URL, ''));

			// lock the backup so retention cant remove it before the new host restores it.
			// the daily system task unlocks it after MIGRATION_LOCK_TTL_DAYS.
			$snapshot->setLocked(true);
			$snapshot->setLockedTTL(self::MIGRATION_LOCK_TTL_DAYS ? time() + (self::MIGRATION_LOCK_TTL_DAYS * 86400) : 0);
			$snapshot->save();

			$this->setStage(self::STAGE_READY);
			$this->setStatus(self::STATUS_READY);
			$this->setCurrentTaskUid('');
			$this->setMessage('Backup complete.');
			$this->save();
		}
	}

	/**
	 * Queue a reindex for this destination and return its unique_id. If one is already running
	 * (eg the auto-reindex from creating the destination), grab that exact one instead of guessing.
	 */
	private function _ensureReindex(Destination $destination, bool $crossDomain=false):?string {
		try {
			$item = $destination->addToQueue($crossDomain);
			return $item->getUniqueId();
		} catch (QueueException $e) {
			$row = QueueItem::query()
				->where([QueueItem::TYPE, '=', Queue::QUEUE_TYPE_REINDEX])
				->where([QueueItem::ITEM_ID, '=', $destination->getId()])
				->where([QueueItem::STATUS, '<', Queue::STATUS_DONE])
				->getQuery()->first();
			if($row && !empty($row[QueueItem::UNIQUE_ID])) return (string) $row[QueueItem::UNIQUE_ID];
			return null;
		}
	}

	/** Queue a run of the migration backup job and return its QueueItem, reusing one thats already queued. */
	private function _ensureBackupRun(BackupJob $job):?QueueItem {
		try {
			return $job->addToQueue(true);
		} catch (QueueException $e) {
			$row = QueueItem::query()
				->where([QueueItem::TYPE, '=', Queue::QUEUE_TYPE_BACKUP])
				->where([QueueItem::ITEM_ID, '=', $job->getId()])
				->where([QueueItem::STATUS, '<', Queue::STATUS_DONE])
				->getQuery()->first();
			if($row && !empty($row[QueueItem::UNIQUE_ID])) {
				$item = new QueueItem();
				$item->loadByUniqueId($row[QueueItem::UNIQUE_ID]);
				return $item->getId() ? $item : null;
			}
			return null;
		}
	}

	// ---- destination role ----

	private function _advanceDestReindex():void {
		$uid = $this->getCurrentTaskUid();

		if(!$uid) {
			$destination = new Destination($this->getDestinationId());
			if(!$destination->getId()) { $this->fail('Destination not found'); return; }

			$uid = $this->_ensureReindex($destination, true);   // forced cross-domain so we can see the source host's backups
			if(!$uid) { $this->fail('Could not start the destination reindex'); return; }

			$this->_ownTask($uid);
			$this->setMessage('Indexing the destination...');
			$this->save();
			return;
		}

		$status = $this->_taskStatus($uid);
		if($status === null) return;
		if($status >= Queue::STATUS_FAILED) { $this->fail('The destination reindex failed'); return; }
		if($status === Queue::STATUS_DONE || $status === Queue::STATUS_PARTIALLY) {
			$this->setStage(self::STAGE_DEST_RESTORE);
			$this->setCurrentTaskUid('');
			$this->setMessage('Locating your backup...');
			$this->save();
		}
	}

	private function _advanceDestRestore():void {
		$uid = $this->getCurrentTaskUid();

		if(!$uid) {
			// catch and show the real reason. otherwise a non-QueueException (eg a SleekDB error from
			// locate/enqueue) bubbles up to advanceAll()'s catch and freezes the migration with no error.
			try {
				$snapshot = $this->_locateSnapshot();   // exact match by (name, destination_id)
				if(!$snapshot) { $this->fail('Your migration backup was not found on this destination'); return; }
				$this->setSnapshotId($snapshot->getId());

				$item = $this->_ensureRestore($snapshot);
			} catch (\Throwable $e) {
				$this->fail('Could not prepare the restore: ' . $e->getMessage());
				return;
			}
			if(!$item) { $this->fail('Could not start the restore (another restore may be in progress)'); return; }

			$this->_ownTask($item->getUniqueId());
			$this->setMessage('Preparing the restore...');
			$this->save();
			return;
		}

		$item = new QueueItem();
		$item->loadByUniqueId($uid);
		if(!$item->getId()) return;
		$status = (int) $item->getStatus();

		if($status >= Queue::STATUS_FAILED) { $this->fail('The restore failed'); return; }

		// pre-restore done: the restore URL is ready. hand off to the user but KEEP the task uid so
		// reconcileDestReady() can keep watching this item and flip us to completed/failed later.
		if($status === Queue::STATUS_RESTORE_WAITING_FOR_RESTORE) {
			$data = $item->getItemData();
			if(method_exists($data, 'getRestoreURL')) $this->setRestoreUrl($data->getRestoreURL());
			$this->setStage(self::STAGE_DEST_READY);
			$this->setStatus(self::STATUS_READY);
			$this->setMessage('Ready to complete the restore.');
			$this->save();
			return;
		}

		// Fully restored server-side (e.g. JB engine path).
		if($status === Queue::STATUS_DONE || $status === Queue::STATUS_PARTIALLY) {
			$this->setStage(self::STAGE_DEST_READY);
			$this->setStatus(self::STATUS_COMPLETED);
			$this->setCurrentTaskUid('');
			$this->setMessage('Restore complete.');
			$this->save();
		}
	}

	/**
	 * Watch the handed-off restore task while a dest migration sits at dest_ready. Runs from advanceAll()
	 * and on read from MigrationGet/List (advance() no longer runs once status is READY). Flips the
	 * migration to completed/failed/aborted when the restore hits a terminal status.
	 *
	 * Known gap: if the restore item was already removed (eg "Clear completed") we cant tell the outcome,
	 * so we leave it at READY.
	 */
	public function reconcileDestReady():void {
		if($this->getRole() !== self::ROLE_DESTINATION) return;
		if($this->getStage() !== self::STAGE_DEST_READY) return;
		if($this->getStatus() !== self::STATUS_READY) return;

		$uid = $this->getCurrentTaskUid();
		if(!$uid) return;

		$item = new QueueItem();
		$item->loadByUniqueId($uid);
		if(!$item->getId()) return;                 // item gone (cleared) - cant tell, leave as-is
		$status = (int) $item->getStatus();

		if($status === Queue::STATUS_DONE || $status === Queue::STATUS_PARTIALLY) {
			$this->setStatus(self::STATUS_COMPLETED);
			$this->setCurrentTaskUid('');
			$this->setMessage('Restore complete.');
			$this->save();
			return;
		}

		if($status >= Queue::STATUS_FAILED) {       // FAILED(102), ABORTED(103), NEVER_FINISHED(104)
			$aborted = ($status === Queue::STATUS_ABORTED);
			$this->setStatus($aborted ? self::STATUS_ABORTED : self::STATUS_FAILED);
			$this->setCurrentTaskUid('');
			$this->setError($aborted ? 'The restore was canceled' : 'The restore failed');
			$this->setMessage($aborted ? 'The restore was canceled' : 'The restore failed');
			$this->save();
		}
		// else: 40 (waiting) or 50-75 (restore running) - stay READY, keep watching.
	}

	/**
	 * User cancel. Aborts the current/last owned queue item (so nothing keeps running and a leftover
	 * pre-restore item cant block a fresh start) and marks the migration aborted so the wizard starts clean.
	 */
	public function abort():void {
		$uids = $this->getTaskUids();
		$uid  = $this->getCurrentTaskUid();
		if(!$uid && $uids) $uid = (string) end($uids);
		if($uid) {
			try {
				$item = new QueueItem();
				$item->loadByUniqueId($uid);
				if($item->getId() && (int) $item->getStatus() < Queue::STATUS_DONE) $item->abort();
			} catch (\Throwable $e) { /* best-effort: still mark the migration aborted below */ }
		}
		$this->_clearMigrationJobDestination();
		$this->setStatus(self::STATUS_ABORTED);
		$this->setCurrentTaskUid('');
		$this->setMessage('Migration canceled');
		$this->setError('Migration canceled');
		$this->save();
	}

	/**
	 * On read, spot a dead owned task (queue status FAILED/ABORTED/NEVER_FINISHED) and flip a running
	 * migration to failed, so the wizard shows "Try again" now instead of waiting for a cron tick. A 104
	 * item is terminal - the queue never re-runs it (getNext only takes status < DONE) - so we must fail.
	 *
	 * Failure only: DONE/PARTIALLY are left to advance(), wich also locates + locks the snapshot.
	 */
	public function reconcileFailure():void {
		if($this->getStatus() !== self::STATUS_RUNNING) return;
		$uid = $this->getCurrentTaskUid();
		if(!$uid) return;

		$status = $this->_taskStatus($uid);
		if($status === null || $status < Queue::STATUS_FAILED) return;   // still running or done -> leave it to advance()

		switch($this->getStage()) {
			case self::STAGE_REINDEX:
			case self::STAGE_DEST_REINDEX: $this->fail('The destination reindex did not finish'); break;
			case self::STAGE_BACKUP:       $this->fail('The migration backup did not finish'); break;
			case self::STAGE_DEST_RESTORE: $this->fail('The restore did not finish'); break;
			default:                       $this->fail('The migration task did not finish'); break;
		}
	}

	private function _ensureRestore(Snapshot $snapshot):?QueueItem {
		$options = QueueItemRestore::OPTION_RESTORE_FILES_ENTIRE | QueueItemRestore::OPTION_RESTORE_DATABASE_ENTIRE;
		try {
			return $snapshot->addToRestoreQueue($options);
		} catch (QueueException $e) {
			return null;   // another restore already in progress
		}
	}

	private function _findOrCreateMigrationJob():?BackupJob {
		$destination = new Destination($this->getDestinationId());
		if(!$destination->getId()) return null;

		// One shared hidden job for all migrations.
		$rows = BackupJob::query()->where([BackupJob::MIGRATION, '=', true])->getQuery()->fetch();
		usort($rows, function($a, $b) { return ((int) ($a[JetBackup::ID_FIELD] ?? 0)) <=> ((int) ($b[JetBackup::ID_FIELD] ?? 0)); });
		$job = null;
		foreach($rows as $row) {
			$id = (int) ($row[JetBackup::ID_FIELD] ?? 0);
			if(!$id) continue;
			if(!$job) $job = new BackupJob($id);
			else { try { (new BackupJob($id))->delete(); } catch (\Throwable $e) {} }
		}
		if(!$job) $job = new BackupJob();

		// Point it at the destination chosen for this run.
		$job->setName('Migration backup');
		$job->setType(BackupJob::TYPE_ACCOUNT);
		$job->setContains(BackupJob::BACKUP_ACCOUNT_CONTAINS_FULL);
		$job->setDestinations([$destination->getId()]);
		$job->setEnabled(true);
		$job->setSchedules([]);
		$job->setHidden(true);
		$job->setMigration(true);
		$job->validateFields();
		$job->save();
		return $job;
	}

	/** Find the exact snapshot this migration made, by (name, destination_id) - not "newest full". */
	private function _locateSnapshot():?Snapshot {
		if(!$this->getSnapshotName()) return null;
		$row = Snapshot::query()
			->where([Snapshot::NAME, '=', $this->getSnapshotName()])
			->where([Snapshot::DESTINATION_ID, '=', $this->getDestinationId()])
			->getQuery()->first();
		if(!$row || empty($row[JetBackup::ID_FIELD])) return null;
		return new Snapshot((int) $row[JetBackup::ID_FIELD]);
	}

	private function _taskStatus(string $uid):?int {
		$item = new QueueItem();
		$item->loadByUniqueId($uid);
		if(!$item->getId()) return null;
		return (int) $item->getStatus();
	}

	private function _ownTask(string $uid):void {
		$this->setCurrentTaskUid($uid);
		$uids = $this->getTaskUids();
		if(!in_array($uid, $uids, true)) { $uids[] = $uid; $this->setTaskUids($uids); }
	}

	public function fail(string $message):void {
		$this->_clearMigrationJobDestination();
		$this->setStatus(self::STATUS_FAILED);
		$this->setError($message);
		$this->setMessage($message);
		$this->save();
	}

	/** Source flow: user confirmed they copied the migration code. Close it off. */
	public function complete():void {
		if($this->getStatus() !== self::STATUS_READY) return;
		$this->_clearMigrationJobDestination();
		$this->setStatus(self::STATUS_COMPLETED);
		$this->setMessage('Migration code generated.');
		$this->save();
	}

	/** After a migration ends, release the shared migration job from its destination so that
	 *  destination can be deleted - it gets re-pointed on the next run. */
	private function _clearMigrationJobDestination():void {
		if(!$this->getBackupJobId()) return;
		try {
			$job = new BackupJob($this->getBackupJobId());
			if($job->getId() && $job->isMigration()) { $job->setDestinations([]); $job->save(); }
		} catch (\Throwable $e) { /* best-effort */ }
	}

	public static function findActiveSource():?self {
		return self::_findActive(self::ROLE_SOURCE, 0);   // one source migration at a time (any destination)
	}

	public static function findActiveDestinationForDestination(int $destinationId):?self {
		return self::_findActive(self::ROLE_DESTINATION, $destinationId);
	}

	public static function findActiveSourceForDestination(int $destinationId):?self {
		return self::_findActive(self::ROLE_SOURCE, $destinationId);
	}

	private static function _findActive(string $role, int $destinationId):?self {
		$query = self::query()->where([self::ROLE, '=', $role]);
		if($destinationId) $query = $query->where([self::DESTINATION_ID, '=', $destinationId]);
		$rows = $query->getQuery()->fetch();
		foreach($rows as $row) {
			$status = $row[self::STATUS] ?? '';
			if(($status === self::STATUS_RUNNING || $status === self::STATUS_READY) && !empty($row[JetBackup::ID_FIELD]))
				return new self((int) $row[JetBackup::ID_FIELD]);
		}
		return null;
	}

	/** What the frontend gets. Hides the internal task uids, just the current task's live progress for one bar. */
	public function getDisplay():array {
		$out = [
			JetBackup::ID_FIELD   => $this->getId(),
			self::ROLE            => $this->getRole(),
			self::STAGE           => $this->getStage(),
			self::STATUS          => $this->getStatus(),
			self::SOURCE_SITE_URL => $this->getSourceSiteUrl(),
			self::DESTINATION_ID  => $this->getDestinationId(),
			self::BACKUP_JOB_ID   => $this->getBackupJobId(),
			self::SNAPSHOT_ID     => $this->getSnapshotId(),
			self::SNAPSHOT_NAME   => $this->getSnapshotName(),
			self::JOB_IDENTIFIER  => $this->getJobIdentifier(),
			self::BACKUP_CREATED  => $this->getBackupCreated(),
			self::BACKUP_CONTAINS => $this->getBackupContains(),
			self::BACKUP_SITE_URL => $this->getBackupSiteUrl(),
			self::RESTORE_URL     => $this->getRestoreUrl(),
			self::ERROR           => $this->getError(),
			self::MESSAGE         => $this->getMessage(),
			self::CREATED         => $this->getCreated(),
			self::UPDATED         => $this->getUpdated(),
			'task'                => null,
		];

		$uid = $this->getCurrentTaskUid();
		if($uid) {
			$item = new QueueItem();
			$item->loadByUniqueId($uid);
			if($item->getId()) {
				$progress = $item->getProgress();
				$out['task'] = [
					'status'          => (int) $item->getStatus(),
					'percentage'      => $progress->getPercentage(),
					'message'         => $progress->getMessage(),
					'sub_percentage'  => $progress->getSubPercentage(),
					'sub_message'     => $progress->getSubMessage(),
					'total_sub_items' => $progress->getTotalSubItems(),
				];
			}
		}
		return $out;
	}
}
