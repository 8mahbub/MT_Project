<?php
declare(strict_types=1);
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/schema.php';
require_once __DIR__ . '/config/security.php';

startAppSession();
$pdo = database();
ensureSchema($pdo);
ensureSecuritySchema($pdo);
requireAdmin($pdo);

const MASTER_SETS = [
    'companies' => ['title'=>'Companies','table'=>'companies','columns'=>['id','company_name','contact_person','phone','email','address','website','notes'],'required'=>['company_name']],
    'clients' => ['title'=>'Clients','table'=>'customers','columns'=>['id','customer_name','designation','company_name','phone','alternate_phone','email','notes'],'required'=>['customer_name']],
    'items' => ['title'=>'Items','table'=>'items','columns'=>['id','item_name','description','unit','price'],'required'=>['item_name']],
    'departments' => ['title'=>'Departments','table'=>'departments','columns'=>['id','department_name','key_activities','description'],'required'=>['department_name']],
    'employees' => ['title'=>'Employees','table'=>'employees','columns'=>['id','employee_name','address','mobile','department_name'],'required'=>['employee_name','department_name']],
    'materials' => ['title'=>'Materials Details','table'=>'mt_requisition_materials','columns'=>['id','item_name','description','unit','current_price','is_active','created_by'],'required'=>['item_name']],
];

function dbmTableExists(PDO $pdo, string $table): bool {
    $q=$pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND TABLE_TYPE="BASE TABLE"');
    $q->execute([$table]); return (int)$q->fetchColumn()>0;
}
function dbmColumns(PDO $pdo, string $table): array {
    $q=$pdo->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? ORDER BY ORDINAL_POSITION');
    $q->execute([$table]); return $q->fetchAll(PDO::FETCH_COLUMN);
}
function dbmCount(PDO $pdo, string $table): int {
    if (!dbmTableExists($pdo,$table)) return 0;
    return (int)$pdo->query('SELECT COUNT(*) FROM `'.$table.'`')->fetchColumn();
}
function dbmCsvCell(mixed $value): string {
    $text=(string)($value ?? '');
    if ($text!=='' && !is_numeric($text) && preg_match('/^[=+@\-\t\r]/u',$text)) return "'".$text;
    return $text;
}
function dbmXlsxColumn(int $number): string {
    $name=''; while($number>0){$number--; $name=chr(65+($number%26)).$name; $number=intdiv($number,26);} return $name;
}
function dbmExportXlsx(PDO $pdo, string $key): never {
    if (!isset(MASTER_SETS[$key])) { http_response_code(404); exit('Unknown data list.'); }
    $set=MASTER_SETS[$key]; $table=$set['table'];
    if (!dbmTableExists($pdo,$table)) { http_response_code(404); exit('This data list is not available.'); }
    $columns=array_values(array_filter($set['columns'],fn($c)=>$c==='company_name'&&$key==='clients'||$c==='department_name'&&$key==='employees'||in_array($c,dbmColumns($pdo,$table),true)));
    $select=[];
    foreach($columns as $column) {
        if($column==='company_name'&&$key==='clients') $select[]='co.company_name AS company_name';
        elseif($column==='department_name'&&$key==='employees') $select[]='d.department_name AS department_name';
        else $select[]='t.`'.$column.'`';
    }
    $sql='SELECT '.implode(',',$select).' FROM `'.$table.'` t';
    if($key==='clients') $sql.=' LEFT JOIN companies co ON co.id=t.company_id';
    if($key==='employees') $sql.=' LEFT JOIN departments d ON d.id=t.department_id';
    $sql.=' ORDER BY t.id';
    $xmlEscape=static fn($value)=>htmlspecialchars((string)($value??''),ENT_XML1|ENT_QUOTES,'UTF-8');
    $worksheet='<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
    $rowNo=1;
    foreach(array_merge([$columns],$pdo->query($sql)->fetchAll()) as $row){$worksheet.='<row r="'.$rowNo.'">';foreach(array_values($row) as $i=>$value){$cell=dbmXlsxColumn($i+1).$rowNo;$worksheet.='<c r="'.$cell.'" t="inlineStr"><is><t xml:space="preserve">'.$xmlEscape(dbmCsvCell($value)).'</t></is></c>';}$worksheet.='</row>';$rowNo++;}
    $worksheet.='</sheetData></worksheet>';
    $parts=[
        '[Content_Types].xml'=>'<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>',
        '_rels/.rels'=>'<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
        'xl/workbook.xml'=>'<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="'.htmlspecialchars(substr($table,0,31),ENT_XML1|ENT_QUOTES,'UTF-8').'" sheetId="1" r:id="rId1"/></sheets></workbook>',
        'xl/_rels/workbook.xml.rels'=>'<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>',
        'xl/worksheets/sheet1.xml'=>'<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'.$worksheet,
    ];
    $temp=tempnam(sys_get_temp_dir(),'mtxlsx');$zip=new ZipArchive();
    if($temp===false||$zip->open($temp,ZipArchive::CREATE|ZipArchive::OVERWRITE)!==true)throw new RuntimeException('Could not create Excel workbook.');
    foreach($parts as $name=>$content)$zip->addFromString($name,$content);$zip->close();
    $filename='mt-'.$table.'-'.date('Ymd-His').'.xlsx';header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');header('Content-Disposition: attachment; filename="'.$filename.'"');header('Content-Length: '.filesize($temp));header('Cache-Control: no-store');readfile($temp);unlink($temp);exit;
}
function dbmXlsxRows(string $path): array {
    $zip=new ZipArchive();if($zip->open($path)!==true)throw new RuntimeException('This Excel file could not be opened.');
    $expanded=0;for($i=0;$i<$zip->numFiles;$i++){$stats=$zip->statIndex($i);$expanded+=(int)($stats['size']??0);if($expanded>50*1024*1024){$zip->close();throw new RuntimeException('Excel workbook expands beyond the allowed size.');}}
    if($zip->locateName('xl/vbaProject.bin')!==false){$zip->close();throw new RuntimeException('Macro-enabled workbooks are not accepted. Save the file as .xlsx.');}
    $workbook=$zip->getFromName('xl/workbook.xml');if($workbook===false){$zip->close();throw new RuntimeException('Excel workbook information is missing.');}
    $workbookDoc=new DOMDocument();if(!@$workbookDoc->loadXML($workbook,LIBXML_NONET|LIBXML_NOBLANKS)){$zip->close();throw new RuntimeException('Excel workbook information is invalid.');}
    $workbookPath=new DOMXPath($workbookDoc);$sheetNodes=$workbookPath->query('//*[local-name()="sheet"]');
    if(!$sheetNodes||$sheetNodes->length!==1||trim($sheetNodes->item(0)->getAttribute('name'))===''){$zip->close();throw new RuntimeException('The Excel file must contain exactly one named worksheet.');}
    $sheetName=$sheetNodes->item(0)->getAttribute('name');
    $sheet=$zip->getFromName('xl/worksheets/sheet1.xml');if($sheet===false){$zip->close();throw new RuntimeException('Excel file must contain a first worksheet.');}
    if(strlen($sheet)>50*1024*1024){$zip->close();throw new RuntimeException('Excel worksheet is too large.');}
    $strings=[];$shared=$zip->getFromName('xl/sharedStrings.xml');
    if($shared!==false){$sharedDoc=new DOMDocument();if(!@$sharedDoc->loadXML($shared,LIBXML_NONET|LIBXML_NOBLANKS)){$zip->close();throw new RuntimeException('Excel shared strings are invalid.');}$sharedPath=new DOMXPath($sharedDoc);foreach($sharedPath->query('//*[local-name()="sst"]/*[local-name()="si"]') as $si){$value='';foreach($sharedPath->query('.//*[local-name()="t"]',$si) as $textNode)$value.=$textNode->textContent;$strings[]=$value;}}
    $sheetDoc=new DOMDocument();if(!@$sheetDoc->loadXML($sheet,LIBXML_NONET|LIBXML_NOBLANKS)){$zip->close();throw new RuntimeException('Excel worksheet is invalid.');}$zip->close();$sheetPath=new DOMXPath($sheetDoc);$all=[];
    foreach($sheetPath->query('//*[local-name()="sheetData"]/*[local-name()="row"]') as $row){$values=[];foreach($sheetPath->query('./*[local-name()="c"]',$row) as $cell){if($sheetPath->query('./*[local-name()="f"]',$cell)->length>0)throw new RuntimeException('Formula cells are not accepted. Paste values into the workbook before importing.');$ref=$cell->getAttribute('r');if(!preg_match('/^([A-Z]+)/',$ref,$m))throw new RuntimeException('Excel cell reference is invalid.');$column=0;foreach(str_split($m[1]) as $letter)$column=$column*26+ord($letter)-64;$column--; $type=$cell->getAttribute('t');$value='';if($type==='inlineStr'){foreach($sheetPath->query('./*[local-name()="is"]//*[local-name()="t"]',$cell) as $textNode)$value.=$textNode->textContent;}else{$v=$sheetPath->query('./*[local-name()="v"]',$cell)->item(0);$raw=$v?$v->textContent:'';$value=$type==='s'?($strings[(int)$raw]??''):$raw;}$values[$column]=$value;}$last=$values?max(array_keys($values)):-1;$dense=[];for($i=0;$i<=$last;$i++)$dense[]=$values[$i]??'';$all[]=$dense;}
    return ['sheet_name'=>$sheetName,'rows'=>$all];
}
function dbmClearSet(PDO $pdo, string $table): void {
    $q=$pdo->prepare('SELECT TABLE_NAME,COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE REFERENCED_TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME=?');
    $q->execute([$table]);
    foreach($q->fetchAll() as $ref) {
        $child=(string)$ref['TABLE_NAME']; $col=(string)$ref['COLUMN_NAME'];
        if($child===$table) continue;
        if(dbmTableExists($pdo,$child) && (int)$pdo->query('SELECT COUNT(*) FROM `'.$child.'` WHERE `'.$col.'` IS NOT NULL')->fetchColumn()>0)
            throw new RuntimeException('Existing records in '.$child.' use this list. Remove mode is blocked to protect linked work records.');
    }
    $pdo->exec('DELETE FROM `'.$table.'`');
}
function dbmResolve(PDO $pdo,string $table,string $column,string $nameColumn,string $name): ?int {
    if($name==='') return null;
    $q=$pdo->prepare('SELECT id FROM `'.$table.'` WHERE `'.$nameColumn.'`=? LIMIT 1'); $q->execute([$name]); $id=$q->fetchColumn();
    return $id===false?null:(int)$id;
}
function dbmImportXlsx(PDO $pdo,string $key,array $file,bool $replace): string {
    if(!isset(MASTER_SETS[$key])) throw new RuntimeException('Unknown data list.');
    if(($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK || !is_uploaded_file((string)$file['tmp_name']) || (int)$file['size']>20*1024*1024) throw new RuntimeException('Choose an Excel .xlsx file smaller than 20 MB.');
    $set=MASTER_SETS[$key]; $table=$set['table']; if(!dbmTableExists($pdo,$table)) throw new RuntimeException('This data list is not available.');
    if(strtolower(pathinfo((string)($file['name']??''),PATHINFO_EXTENSION))!=='xlsx')throw new RuntimeException('Only an Excel .xlsx workbook is accepted.');
    $workbook=dbmXlsxRows((string)$file['tmp_name']);$rows=$workbook['rows'];$expected=$set['columns'];$headerIndex=null;$firstContent=[];
    foreach($rows as $i=>$row){$candidate=array_map(static fn($v)=>trim((string)$v),$row);if(!array_filter($candidate,static fn($v)=>$v!==''))continue;if(!$firstContent)$firstContent=$candidate;if($candidate===$expected){$headerIndex=$i;break;}}
    if(!in_array($workbook['sheet_name'],[$table,$set['title']],true))throw new RuntimeException('Wrong worksheet "'.$workbook['sheet_name'].'". For '.$set['title'].', use the exported workbook with the "'.$table.'" worksheet (older exports named "'.$set['title'].'" are also accepted).');
    if($headerIndex===null)throw new RuntimeException('Headings or order do not match. Expected: '.implode(' | ',$expected).'. Found: '.implode(' | ',$firstContent).'. No data was imported.');
    foreach(array_slice($rows,0,$headerIndex) as $leadingRow){$leading=array_values(array_filter(array_map(static fn($v)=>trim((string)$v),$leadingRow),static fn($v)=>$v!==''));if($leading&&!(count($leading)===1&&in_array($leading[0],[$table,$set['title']],true)))throw new RuntimeException('Unexpected content appears before the column headings. No data was imported.');}
    $records=array_slice($rows,$headerIndex+1);$header=$expected;
    $physical=dbmColumns($pdo,$table); $inserted=0; $skipped=0;
    try {
        $pdo->beginTransaction(); if($replace) dbmClearSet($pdo,$table);
        foreach($records as $values) {
            if(!array_filter($values,static fn($value)=>trim((string)$value)!=='')){$skipped++;continue;}
            if(count($values)>count($header) && count(array_filter(array_slice($values,count($header)),static fn($value)=>trim((string)$value)!==''))>0)throw new RuntimeException('A row contains extra data outside the selected list columns. No data was imported.');
            $row=[]; foreach($header as $i=>$col) { $value=isset($values[$i])?trim((string)$values[$i]):''; if(preg_match('/^\'(?=[=+@\-\t\r])/u',$value))$value=substr($value,1); $row[$col]=$value; }
            foreach($set['required'] as $required) if(trim((string)($row[$required]??''))==='') throw new RuntimeException('A row is missing required value for '.$required.'.');
            $data=[];
            foreach($row as $col=>$value) {
                if($col==='company_name'&&$key==='clients') { $id=dbmResolve($pdo,'companies','id','company_name',$value); if($value!==''&&$id===null)throw new RuntimeException('Company "'.$value.'" is not in the Companies list. Import companies first.'); $data['company_id']=$id; continue; }
                if($col==='department_name'&&$key==='employees') { $id=dbmResolve($pdo,'departments','id','department_name',$value); if($id===null)throw new RuntimeException('Department "'.$value.'" is not in the Departments list. Import departments first.'); $data['department_id']=$id; continue; }
                if(in_array($col,$physical,true)) $data[$col]=$value===''?null:$value;
            }
            if($key==='materials') { $data['created_by']=!empty($data['created_by'])?(int)$data['created_by']:(int)(currentAppUser()['id']??0); $data['description_key']=hash('sha256',mb_strtolower(trim((string)($data['description']??'')),'UTF-8')); }
            if(isset($data['id']) && (string)$data['id']==='') unset($data['id']);
            $columns=array_keys($data); $quoted=array_map(fn($c)=>'`'.$c.'`',$columns); $placeholders=array_fill(0,count($columns),'?');
            if(!$columns) { $skipped++; continue; }
            $sql='INSERT INTO `'.$table.'` ('.implode(',',$quoted).') VALUES ('.implode(',',$placeholders).')';
            $sql.=' ON DUPLICATE KEY UPDATE `id`=`id`';
            $stmt=$pdo->prepare($sql);$stmt->execute(array_values($data));if($stmt->rowCount()>0)$inserted++;else $skipped++;
        }
        $pdo->commit();
    } catch(Throwable $e) { if($pdo->inTransaction())$pdo->rollBack(); throw $e; }
    return $inserted.' row(s) added; '.$skipped.' duplicate or blank row(s) skipped.'.($replace?' The previous list was replaced.':' Existing rows were kept.');
}
function dbmSqlIdentifier(string $name): string { return '`'.str_replace('`','``',$name).'`'; }
function dbmSqlBackup(PDO $pdo): never {
    $tables=$pdo->query('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE="BASE TABLE" ORDER BY TABLE_NAME')->fetchAll(PDO::FETCH_COLUMN);
    $filename='mt-project-'.DB_NAME.'-backup-'.date('Ymd-His').'.sql';header('Content-Type: application/sql; charset=UTF-8');header('Content-Disposition: attachment; filename="'.$filename.'"');header('Cache-Control: no-store');
    echo "-- MT Project complete database backup\n-- Created: ".date(DATE_ATOM)."\n-- Includes table definitions and all records, including user accounts and password hashes.\n\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nDROP DATABASE IF EXISTS ".dbmSqlIdentifier(DB_NAME).";\nCREATE DATABASE ".dbmSqlIdentifier(DB_NAME)." DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;\nUSE ".dbmSqlIdentifier(DB_NAME).";\n\n";
    foreach($tables as $table){$id=dbmSqlIdentifier((string)$table);$create=$pdo->query('SHOW CREATE TABLE '.$id)->fetch(PDO::FETCH_NUM);if(!$create||!isset($create[1]))throw new RuntimeException('Could not read table definition for '.$table.'.');echo "DROP TABLE IF EXISTS {$id};\n".$create[1].";\n";$cols=dbmColumns($pdo,(string)$table);if(!$cols)continue;$columnSql=implode(',',array_map('dbmSqlIdentifier',$cols));$q=$pdo->query('SELECT * FROM '.$id);while($row=$q->fetch(PDO::FETCH_ASSOC)){$values=[];foreach($cols as $column){$value=$row[$column]??null;if($value===null){$values[]='NULL';continue;}$quoted=$pdo->quote((string)$value);if($quoted===false)throw new RuntimeException('Could not encode data from table '.$table.'.');$values[]=$quoted;}echo 'INSERT INTO '.$id.' ('.$columnSql.') VALUES ('.implode(',',$values).");\n"; }echo "\n";}
    echo "SET FOREIGN_KEY_CHECKS=1;\n";exit;
}

if(($_SERVER['REQUEST_METHOD']??'GET')==='GET' && isset($_GET['export'])) {
    if($_GET['export']==='full') dbmSqlBackup($pdo);
    dbmExportXlsx($pdo,(string)$_GET['export']);
}
if(($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
    enforceSameOriginPost();
    $token=(string)($_POST['csrf_token']??'');
    if(!isset($_SESSION['dbm_csrf'])||!hash_equals((string)$_SESSION['dbm_csrf'],$token)){http_response_code(403);exit('Security token expired. Reload this page and try again.');}
    try {
        $action=(string)($_POST['action']??'');
        if($action==='import')$message=dbmImportXlsx($pdo,(string)($_POST['dataset']??''),$_FILES['file']??[],isset($_POST['replace']));
        else throw new RuntimeException('Unknown action.');
        $_SESSION['dbm_flash']=['type'=>'success','text'=>$message];
    } catch(Throwable $error) { $_SESSION['dbm_flash']=['type'=>'error','text'=>$error->getMessage()]; }
    header('Location: database-management.php',true,303); exit;
}
if(empty($_SESSION['dbm_csrf']))$_SESSION['dbm_csrf']=bin2hex(random_bytes(32));
$csrf=(string)$_SESSION['dbm_csrf']; $flash=$_SESSION['dbm_flash']??null; unset($_SESSION['dbm_flash']);
$profile=appCompanyProfile($pdo); $companyName=htmlspecialchars($profile['company_name'],ENT_QUOTES,'UTF-8');
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Database Management | <?= $companyName ?></title><link rel="stylesheet" href="assets/css/app.css?v=20261214-db-management"><style>
.dbm-intro{margin-bottom:18px}.dbm-card{padding:20px;border:1px solid var(--line);border-radius:11px;background:#fff}.dbm-card h2{margin:0 0 6px;font-size:16px}.dbm-card p{margin:0;color:var(--muted);font-size:12px;line-height:1.6}.dbm-grid{display:grid;grid-template-columns:1fr 1fr;gap:18px;margin-top:17px}.dbm-field{display:grid;gap:7px}.dbm-field label{font-size:11px;font-weight:700;color:var(--navy)}.dbm-field select,.dbm-field input[type=file]{width:100%;min-height:40px;border:1px solid var(--line);border-radius:7px;background:white;padding:8px 10px;color:var(--navy);box-sizing:border-box}.dbm-field input[type=file]{font-size:11px}.dbm-action{display:flex;gap:9px;align-items:center;flex-wrap:wrap;margin-top:10px}.dbm-replace{display:flex;align-items:flex-start;gap:7px;margin-top:10px;font-size:11px;color:#7a3b27}.dbm-replace input{margin:2px 0 0}.dbm-note{margin-top:13px!important;font-size:11px!important}.dbm-section-title{margin:25px 0 10px;font-size:17px;color:var(--navy)}.dbm-warning{margin-top:12px;padding:12px;border-radius:8px;background:#fff4e7;color:#7c4721;font-size:11px;line-height:1.6}.dbm-flash{margin:12px 0;padding:11px 13px;border-radius:8px;font-size:12px}.dbm-flash.success{background:#eaf7ef;color:#207447}.dbm-flash.error{background:#fff0f0;color:#9c3030}.dbm-backup-actions{display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-top:14px}.dbm-steps{margin:13px 0 0;padding-left:20px;color:var(--muted);font-size:11px;line-height:1.75}@media(max-width:700px){.dbm-grid{grid-template-columns:1fr}.dbm-card{padding:15px}}
</style></head><body><main class="app-shell"><aside class="sidebar"><a class="brand" href="dashboard.php"><?= appCompanyBrand($pdo) ?><span class="brand-name"><?= $companyName ?></span></a><p class="side-label">WORKSPACE</p><nav class="side-nav"><a class="nav-link" href="dashboard.php"><span>Dashboard</span></a><a class="nav-link" href="clients.php"><span>Clients</span></a><a class="nav-link" href="items.php"><span>Items</span></a><a class="nav-link" href="employees.php"><span>Employees</span></a><a class="nav-link" href="task-orders.php"><span>Task Orders</span></a><a class="nav-link" href="requisitions.php"><span>Requisitions</span></a><a class="nav-link" href="delivery-challans.php"><span>Delivery Challans</span></a><a class="nav-link" href="bills.php"><span>Bills</span></a><p class="side-label setting-label">SETTING</p><a class="nav-link active" href="app-control.php"><span>App Control</span></a></nav><div class="sidebar-bottom"><span class="status-dot"></span> Database Management</div></aside><div class="main-area"><header class="topbar"><span class="topbar-label"><?= $companyName ?> <span class="crumb-separator">/</span> DATABASE MANAGEMENT</span></header><section class="intro dbm-intro"><h1>Database Management</h1><p class="intro-copy">Import or export one reference list at a time, or save a complete MySQL backup.</p><a class="text-action" href="app-control.php">&larr; Back to App Control</a></section>
<?php if($flash): ?><div class="dbm-flash <?= htmlspecialchars($flash['type'],ENT_QUOTES,'UTF-8') ?>" role="status"><?= htmlspecialchars($flash['text'],ENT_QUOTES,'UTF-8') ?></div><?php endif; ?>
<h2 class="dbm-section-title">Excel list import and export</h2><section class="dbm-card"><h2>Choose a data table</h2><p>Use the exported workbook as the template. Its worksheet name and all column headings must match the selected table exactly.</p><div class="dbm-grid"><form method="get" action="database-management.php"><div class="dbm-field"><label for="exportTable">Export table</label><select id="exportTable" name="export" required><option value="" selected disabled>Select a table</option><?php foreach(MASTER_SETS as $key=>$set): if(dbmTableExists($pdo,$set['table'])): ?><option value="<?= htmlspecialchars($key,ENT_QUOTES,'UTF-8') ?>"><?= htmlspecialchars($set['title'].' ('.$set['table'].')',ENT_QUOTES,'UTF-8') ?> — <?= number_format(dbmCount($pdo,$set['table'])) ?> rows</option><?php endif; endforeach; ?></select></div><div class="dbm-action"><button class="button button-primary" type="submit">Export Excel workbook</button></div></form><form method="post" enctype="multipart/form-data" onsubmit="return !document.getElementById('replaceList').checked || confirm('Clear the selected list before importing this workbook?');"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf,ENT_QUOTES,'UTF-8') ?>"><input type="hidden" name="action" value="import"><div class="dbm-field"><label for="importTable">Import into table</label><select id="importTable" name="dataset" required><option value="" selected disabled>Select a table</option><?php foreach(MASTER_SETS as $key=>$set): if(dbmTableExists($pdo,$set['table'])): ?><option value="<?= htmlspecialchars($key,ENT_QUOTES,'UTF-8') ?>"><?= htmlspecialchars($set['title'].' ('.$set['table'].')',ENT_QUOTES,'UTF-8') ?></option><?php endif; endforeach; ?></select><label for="importFile" style="margin-top:4px">Excel workbook (.xlsx)</label><input id="importFile" type="file" name="file" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required></div><label class="dbm-replace"><input id="replaceList" type="checkbox" name="replace" value="1">Clear this list first, then import the workbook</label><div class="dbm-action"><button class="button button-primary" type="submit">Validate and import</button></div></form></div><p class="dbm-note">The importer rejects a mismatched worksheet name, missing/reordered/extra headings, formulas, and data outside the selected columns. Without the clear option, existing rows remain and duplicates are skipped. Clearing is blocked when saved work links to that table.</p><p class="dbm-note">Import Companies and Departments before importing clients or employees that refer to them.</p></section>
<h2 class="dbm-section-title">Complete database backup</h2><section class="dbm-card"><h2>Download MySQL backup (.sql)</h2><p>This standard MySQL backup contains the database structure and every table's data, including app user accounts and password hashes. Passwords are not stored in readable form.</p><div class="dbm-warning"><strong>Restoring replaces the entire database named <?= htmlspecialchars(DB_NAME,ENT_QUOTES,'UTF-8') ?>.</strong> The SQL script drops and recreates that database. Import only when you intend to replace it.</div><div class="dbm-backup-actions"><a class="button button-primary button-link" href="database-management.php?export=full">Download full SQL backup</a><a class="button button-secondary button-link" href="http://localhost/phpmyadmin/" target="_blank" rel="noopener">Open phpMyAdmin</a></div><ol class="dbm-steps"><li>Download the .sql backup.</li><li>In phpMyAdmin, choose Import, select the downloaded file, and start the import.</li><li>The script recreates the database, tables, and records.</li></ol></section><footer><?= $companyName ?> | Database Management</footer></div></main><script src="assets/js/report-nav.js?v=20261214-nav" defer></script><script src="assets/js/reminders.js?v=20261227-resizable-todo" defer></script></body></html>
