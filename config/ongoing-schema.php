<?php
declare(strict_types=1);

function ensureOngoingActivitySchema(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS mt_ongoing_activities (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id INT UNSIGNED NOT NULL,
        daily_entry_id BIGINT UNSIGNED NULL,
        activity_type VARCHAR(100) NOT NULL DEFAULT 'work',
        title VARCHAR(190) NOT NULL,
        company_name VARCHAR(190) NULL,
        reference_label VARCHAR(190) NULL,
        details TEXT NULL,
        remarks TEXT NULL,
        started_at DATETIME NULL,
        active_since DATETIME NULL,
        elapsed_seconds INT UNSIGNED NOT NULL DEFAULT 0,
        ended_at DATETIME NULL,
        forwarded_at DATETIME NULL,
        completion_note TEXT NULL,
        status ENUM('pending','running','hold','forwarded','completed') NOT NULL DEFAULT 'pending',
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_mt_ongoing_status_start (status,started_at),
        KEY idx_mt_ongoing_user (user_id,status),
        UNIQUE KEY uq_mt_ongoing_daily_entry (daily_entry_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $columnExists=static function(string $column) use($pdo):bool {
        $q=$pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mt_ongoing_activities' AND COLUMN_NAME=:column_name");
        $q->execute(['column_name'=>$column]);return (bool)$q->fetchColumn();
    };
    if(!$columnExists('daily_entry_id'))$pdo->exec('ALTER TABLE mt_ongoing_activities ADD COLUMN daily_entry_id BIGINT UNSIGNED NULL AFTER user_id');
    if(!$columnExists('company_name'))$pdo->exec('ALTER TABLE mt_ongoing_activities ADD COLUMN company_name VARCHAR(190) NULL AFTER title');
    if(!$columnExists('forwarded_at'))$pdo->exec('ALTER TABLE mt_ongoing_activities ADD COLUMN forwarded_at DATETIME NULL AFTER ended_at');
    $elapsedColumnAdded=false;
    if(!$columnExists('active_since'))$pdo->exec('ALTER TABLE mt_ongoing_activities ADD COLUMN active_since DATETIME NULL AFTER started_at');
    if(!$columnExists('elapsed_seconds')){$pdo->exec('ALTER TABLE mt_ongoing_activities ADD COLUMN elapsed_seconds INT UNSIGNED NOT NULL DEFAULT 0 AFTER active_since');$elapsedColumnAdded=true;}
    if(!$columnExists('remarks'))$pdo->exec('ALTER TABLE mt_ongoing_activities ADD COLUMN remarks TEXT NULL AFTER details');
    $activityType=(string)$pdo->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mt_ongoing_activities' AND COLUMN_NAME='activity_type'")->fetchColumn();
    if(str_starts_with($activityType,'enum('))$pdo->exec("ALTER TABLE mt_ongoing_activities MODIFY activity_type VARCHAR(100) NOT NULL DEFAULT 'work'");
    $nullable=(string)$pdo->query("SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mt_ongoing_activities' AND COLUMN_NAME='started_at'")->fetchColumn();
    if($nullable==='NO')$pdo->exec('ALTER TABLE mt_ongoing_activities MODIFY started_at DATETIME NULL');
    $statusType=(string)$pdo->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mt_ongoing_activities' AND COLUMN_NAME='status'")->fetchColumn();
    if(str_contains($statusType,"'ongoing'")||!str_contains($statusType,"'hold'")||!str_contains($statusType,"'forwarded'")){
        $pdo->exec("ALTER TABLE mt_ongoing_activities MODIFY status ENUM('pending','running','hold','forwarded','completed','ongoing') NOT NULL DEFAULT 'pending'");
        $pdo->exec("UPDATE mt_ongoing_activities SET status='running' WHERE status='ongoing'");
        $pdo->exec("ALTER TABLE mt_ongoing_activities MODIFY status ENUM('pending','running','hold','forwarded','completed') NOT NULL DEFAULT 'pending'");
    }
    $hasIndex=$pdo->query("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mt_ongoing_activities' AND INDEX_NAME='uq_mt_ongoing_daily_entry'")->fetchColumn();
    if(!(int)$hasIndex)$pdo->exec('ALTER TABLE mt_ongoing_activities ADD UNIQUE KEY uq_mt_ongoing_daily_entry (daily_entry_id)');
    $pdo->exec("CREATE TABLE IF NOT EXISTS mt_ongoing_activity_updates (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        activity_id BIGINT UNSIGNED NOT NULL,
        user_id INT UNSIGNED NOT NULL,
        action_type ENUM('done','hold','forward','resume') NOT NULL,
        note TEXT NULL,
        created_at DATETIME NOT NULL,
        KEY idx_mt_ongoing_updates_activity (activity_id,created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    if($elapsedColumnAdded){
        $activities=$pdo->query("SELECT id,started_at,ended_at,updated_at,status FROM mt_ongoing_activities WHERE daily_entry_id IS NOT NULL ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
        $updates=$pdo->query("SELECT activity_id,action_type,created_at FROM mt_ongoing_activity_updates ORDER BY activity_id,created_at,id")->fetchAll(PDO::FETCH_ASSOC);
        $updatesByActivity=[];foreach($updates as $update)$updatesByActivity[(int)$update['activity_id']][]=$update;
        $backfill=$pdo->prepare('UPDATE mt_ongoing_activities SET elapsed_seconds=:elapsed,active_since=:active_since WHERE id=:id');
        foreach($activities as $activity){
            $activeStart=$activity['started_at'];$elapsed=0;
            foreach($updatesByActivity[(int)$activity['id']]??[] as $update){
                $eventAt=(string)$update['created_at'];
                if(in_array($update['action_type'],['hold','forward','done'],true)){if($activeStart){$elapsed+=max(0,strtotime($eventAt)-strtotime((string)$activeStart));$activeStart=null;}}
                elseif($update['action_type']==='resume'&&!$activeStart)$activeStart=$eventAt;
            }
            if($activity['status']==='running'){$activeSince=$activeStart?:$activity['started_at'];}
            else{if($activeStart){$stopAt=$activity['status']==='completed'&&$activity['ended_at']?$activity['ended_at']:$activity['updated_at'];$elapsed+=max(0,strtotime((string)$stopAt)-strtotime((string)$activeStart));}$activeSince=null;}
            $backfill->execute(['elapsed'=>$elapsed,'active_since'=>$activeSince,'id'=>$activity['id']]);
        }
        $pdo->exec("UPDATE mt_ongoing_activities SET active_since=started_at WHERE status='running' AND active_since IS NULL AND started_at IS NOT NULL");
    }
}
