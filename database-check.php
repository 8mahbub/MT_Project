<?php
declare(strict_types=1);
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/schema.php';
require_once __DIR__ . '/config/security.php';

$remoteAddress=(string)($_SERVER['REMOTE_ADDR']??'');
if(!in_array($remoteAddress,['127.0.0.1','::1'],true)){
    http_response_code(404);
    exit;
}

$result=['connected'=>false,'error'=>null,'schema_error'=>null,'schema_status'=>'Not checked','database'=>DB_NAME,'host'=>DB_HOST,'port'=>DB_PORT,'server_version'=>null,'table_count'=>null,'missing_tables'=>[],'assignment_delete_rule'=>null];
if(!extension_loaded('pdo_mysql'))$result['error']='PHP extension pdo_mysql is not loaded.';
else{
    try{
        $pdo=database();
        $result['connected']=true;
        try{ensureSchema($pdo);ensureSecuritySchema($pdo);$result['schema_status']='Passed';}
        catch(Throwable $error){$result['schema_status']='Failed';$result['schema_error']=$error instanceof PDOException?'PDO '.$error->getCode().': '.$error->getMessage():get_class($error).': '.$error->getMessage();}
        $result['database']=(string)$pdo->query('SELECT DATABASE()')->fetchColumn();
        $result['server_version']=(string)$pdo->query('SELECT VERSION()')->fetchColumn();
        $result['table_count']=(int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()")->fetchColumn();
        $required=['customers','employees','departments','mt_task_orders','mt_task_order_items','mt_employee_assignments','mt_employee_assignment_updates'];
        $stmt=$pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()");
        $present=$stmt->fetchAll(PDO::FETCH_COLUMN);
        $result['missing_tables']=array_values(array_diff($required,$present));
        $fk=$pdo->query("SELECT DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='mt_employee_assignments' AND CONSTRAINT_NAME='fk_mt_employee_assignments_task_order'")->fetchColumn();
        $result['assignment_delete_rule']=$fk===false?'not found':$fk;
    }catch(Throwable $error){
        $result['error']=$error instanceof PDOException?'PDO '.$error->getCode().': '.$error->getMessage():get_class($error).': '.$error->getMessage();
    }
}
function dbCheckH(mixed $value):string{return htmlspecialchars((string)$value,ENT_QUOTES,'UTF-8');}
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Database Diagnostic | MT Project</title><style>
body{margin:0;background:#f4f6f9;color:#24364b;font:14px Arial,sans-serif}.wrap{max-width:780px;margin:40px auto;padding:0 16px}.card{background:#fff;border:1px solid #dfe5ec;border-radius:12px;padding:22px;box-shadow:0 8px 24px #13243b0b}h1{margin:0 0 8px;font-size:22px}.muted{color:#68788a;font-size:13px}.status{padding:12px 14px;border-radius:8px;margin:16px 0;background:<?= $result['connected']?'#eaf7ef':'#fff0ef' ?>;color:<?= $result['connected']?'#177245':'#a92e2e' ?>;font-weight:700}.grid{display:grid;grid-template-columns:190px 1fr;border:1px solid #e7ebf0;border-radius:8px;overflow:hidden}.grid div{padding:10px 12px;border-bottom:1px solid #e7ebf0}.grid div:nth-child(odd){background:#f8fafc;font-weight:700}.grid div:nth-last-child(-n+2){border-bottom:0}.error{white-space:pre-wrap;overflow-wrap:anywhere;color:#8e2020;font:12px Consolas,monospace}.hint{margin-top:16px;padding:12px;border-radius:8px;background:#f1f5fa;color:#53657b;font-size:12px;line-height:1.6}a{color:#245ca8}
</style></head><body><main class="wrap"><section class="card"><h1>MT Project database check</h1><p class="muted">Checks the connection and runs the same schema bootstrap used by application pages. It may apply pending schema migrations.</p><div class="status"><?= $result['connected']?'Database connection successful':'Database connection failed' ?></div><div class="grid"><div>Host</div><div><?= dbCheckH($result['host']) ?></div><div>Port</div><div><?= dbCheckH($result['port']) ?></div><div>Database</div><div><?= dbCheckH($result['database']) ?></div><div>PDO MySQL driver</div><div><?= extension_loaded('pdo_mysql')?'Loaded':'Missing' ?></div><?php if($result['connected']): ?><div>Schema bootstrap</div><div><?= dbCheckH($result['schema_status']) ?></div><div>MariaDB / MySQL</div><div><?= dbCheckH($result['server_version']) ?></div><div>Table count</div><div><?= dbCheckH($result['table_count']) ?></div><div>Missing required tables</div><div><?= $result['missing_tables']?dbCheckH(implode(', ',$result['missing_tables'])):'None' ?></div><div>Employee assignment delete rule</div><div><?= dbCheckH($result['assignment_delete_rule']) ?></div><?php endif; ?></div><?php if($result['error']): ?><h2>Exact connection error</h2><div class="error"><?= dbCheckH($result['error']) ?></div><div class="hint">Common causes: <b>2002</b> means the configured host/port is unreachable; <b>1045</b> means MySQL username/password do not match; <b>1049</b> means the configured database name does not exist.</div><?php endif; ?><?php if($result['schema_error']): ?><h2>Exact schema error</h2><div class="error"><?= dbCheckH($result['schema_error']) ?></div><?php endif; ?><?php if($result['missing_tables']): ?><div class="hint">Some required tables are still missing. Review the schema error above.</div><?php endif; ?><p style="margin-top:18px"><a href="dashboard.php">Return to Dashboard</a></p></section></main></body></html>
