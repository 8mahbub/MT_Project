<?php
declare(strict_types=1);

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/schema.php';
require_once __DIR__ . '/config/security.php';
require_once __DIR__ . '/config/company-receiving.php';

function jsonResponse(array $data, int $status = 200): never
{
    global $action, $pdo;
    if ($status < 400 && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($action, $pdo) && $pdo instanceof PDO && $action !== 'save_ui_preference') {
        recordBusinessReportEvent($pdo, (string)$action, $data);
        recordApiActivity($pdo, (string)$action, $data);
    }
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function clearUiPreferencesForScope(PDO $pdo,string $scope): void
{
    if(!preg_match('/^[a-z][a-z0-9_.:-]{0,79}$/',$scope))throw new InvalidArgumentException('Invalid UI preference scope.');
    $pdo->prepare('DELETE FROM mt_ui_preferences WHERE scope_key=:scope')->execute(['scope'=>$scope]);
}

function reminderNextOccurrence(PDO $pdo, array $reminder): void
{
    $rule=(string)($reminder['repeat_rule']??'once');
    if(!in_array($rule,['daily','weekly'],true)||(int)($reminder['next_reminder_id']??0)>0)return;
    $zone=new DateTimeZone('Asia/Dhaka');
    $due=DateTimeImmutable::createFromFormat('Y-m-d H:i:s',(string)$reminder['due_at'],$zone);
    if(!$due)return;
    $interval=new DateInterval($rule==='daily'?'P1D':'P7D');$now=new DateTimeImmutable('now',$zone);
    do{$due=$due->add($interval);}while($due<=$now);
    $nextDue=$due->format('Y-m-d H:i:s');
    $insert=$pdo->prepare("INSERT INTO mt_reminders(user_id,title,details,due_at,repeat_rule,is_important) VALUES(:user,:title,:details,:due,:rule,:important)");
    $insert->execute(['user'=>(int)$reminder['user_id'],'title'=>$reminder['title'],'details'=>$reminder['details'],'due'=>$nextDue,'rule'=>$rule,'important'=>(int)($reminder['is_important']??0)]);
    $pdo->prepare('UPDATE mt_reminders SET next_reminder_id=:next WHERE id=:id AND user_id=:user')->execute(['next'=>(int)$pdo->lastInsertId(),'id'=>(int)$reminder['id'],'user'=>(int)$reminder['user_id']]);
}

function mergeDuplicateRequisitionLines(array $lines): array
{
    $merged=[];$positions=[];
    foreach($lines as $line){
        $key=json_encode([
            mb_strtolower(trim((string)($line['item_name']??''))),
            mb_strtolower(trim((string)($line['description']??''))),
            mb_strtolower(trim((string)($line['size_text']??''))),
            mb_strtolower(trim((string)($line['unit']??''))),
            number_format((float)($line['unit_price']??0),2,'.',''),
        ],JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);
        if(isset($positions[$key])){
            $i=$positions[$key];
            $merged[$i]['quantity']=number_format((float)$merged[$i]['quantity']+(float)$line['quantity'],3,'.','');
            $merged[$i]['total_units']=number_format((float)$merged[$i]['total_units']+(float)$line['total_units'],3,'.','');
            $merged[$i]['line_total']=number_format((float)$merged[$i]['line_total']+(float)$line['line_total'],2,'.','');
            continue;
        }
        $line['serial_no']=count($merged)+1;
        $positions[$key]=count($merged);
        $merged[]=$line;
    }
    return $merged;
}

function sizeToSquareFeet(?string $value): ?float
{
    $value = trim((string)$value);
    if ($value === '') return null;
    if (preg_match('/^\s*(\d+(?:\.\d+)?)\s*(?:sft|sq\.?\s*ft|sqft|square\s*(?:feet|foot))?\s*$/iu', $value, $area)) {
        return round((float)$area[1], 4);
    }
    $pattern = "~^\\s*(\\d+(?:\\.\\d+)?)\\s*(ft|feet|foot|in|inch|inches|[\\x27\\x22\\x{2032}\\x{2033}])?\\s*[x\\x{00D7}]\\s*(\\d+(?:\\.\\d+)?)\\s*(ft|feet|foot|in|inch|inches|[\\x27\\x22\\x{2032}\\x{2033}])?\\s*$~iu";
    if (!preg_match($pattern, $value, $parts)) return null;
    $unitOne = strtolower($parts[2] ?? '');
    $unitTwo = strtolower($parts[4] ?? '');
    if ($unitOne === '' && $unitTwo === '') { $unitOne = $unitTwo = 'in'; }
    elseif ($unitOne === '') $unitOne = $unitTwo;
    elseif ($unitTwo === '') $unitTwo = $unitOne;
    $isFeet = static fn(string $unit): bool => in_array($unit, ['ft', 'feet', 'foot', "'", '′'], true);
    $widthInches = (float)$parts[1] * ($isFeet($unitOne) ? 12 : 1);
    $heightInches = (float)$parts[3] * ($isFeet($unitTwo) ? 12 : 1);
    return round(($widthInches * $heightInches) / 144, 4);
}

function isSquareFootUnit(string $unit): bool
{
    $normalized = strtolower(str_replace([' ', '.'], '', trim($unit)));
    return in_array($normalized, ['sft', 'sqft'], true);
}

function materialDescriptionKey(?string $description): string
{
    return hash('sha256', mb_strtolower(trim((string)$description), 'UTF-8'));
}

function saveRequisitionMaterialRate(PDO $pdo, array $line, int $selectedMaterialId, int $requisitionId, string $requisitionNumber): int
{
    $owner = currentOwnerId();
    $descriptionKey = materialDescriptionKey($line['description'] ?? null);
    $material = false;
    if ($selectedMaterialId > 0) {
        $byId = $pdo->prepare('SELECT id,unit,current_price FROM mt_requisition_materials WHERE id=:id AND created_by=:owner AND item_name=:name AND unit=:unit AND description_key=:description_key LIMIT 1 FOR UPDATE');
        $byId->execute(['id' => $selectedMaterialId, 'owner' => $owner, 'name' => $line['item_name'], 'unit' => $line['unit'], 'description_key' => $descriptionKey]);
        $material = $byId->fetch();
    }
    if (!$material) {
        $byNameUnit = $pdo->prepare('SELECT id,unit,current_price FROM mt_requisition_materials WHERE created_by=:owner AND item_name=:name AND unit=:unit AND description_key=:description_key LIMIT 1 FOR UPDATE');
        $byNameUnit->execute(['owner' => $owner, 'name' => $line['item_name'], 'unit' => $line['unit'], 'description_key' => $descriptionKey]);
        $material = $byNameUnit->fetch();
    }

    $price = number_format((float)$line['unit_price'], 2, '.', '');
    $now = (new DateTimeImmutable('now', new DateTimeZone('Asia/Dhaka')))->format('Y-m-d H:i:s');
    $history = $pdo->prepare('INSERT INTO mt_requisition_material_price_history(material_id,old_price,new_price,unit,effective_at,source,requisition_id,changed_by,note) VALUES(:material,:old_price,:new_price,:unit,:effective,:source,:requisition,:user,:note)');
    if ($material) {
        $materialId = (int)$material['id'];
        $oldPrice = number_format((float)$material['current_price'], 2, '.', '');
        $pdo->prepare('UPDATE mt_requisition_materials SET description=:description,description_key=:description_key,current_price=:price,is_active=1 WHERE id=:id')
            ->execute(['description' => $line['description'], 'description_key' => $descriptionKey, 'price' => $price, 'id' => $materialId]);
        if ($oldPrice !== $price) $history->execute(['material' => $materialId, 'old_price' => $oldPrice, 'new_price' => $price, 'unit' => $line['unit'], 'effective' => $now, 'source' => 'requisition', 'requisition' => $requisitionId, 'user' => $owner, 'note' => 'Updated from ' . $requisitionNumber]);
        return $materialId;
    }

    $pdo->prepare('INSERT INTO mt_requisition_materials(item_name,description,description_key,unit,current_price,created_by) VALUES(:name,:description,:description_key,:unit,:price,:owner)')
        ->execute(['name' => $line['item_name'], 'description' => $line['description'], 'description_key' => $descriptionKey, 'unit' => $line['unit'], 'price' => $price, 'owner' => $owner]);
    $materialId = (int)$pdo->lastInsertId();
    $history->execute(['material' => $materialId, 'old_price' => null, 'new_price' => $price, 'unit' => $line['unit'], 'effective' => $now, 'source' => 'initial', 'requisition' => $requisitionId, 'user' => $owner, 'note' => 'Added from ' . $requisitionNumber]);
    return $materialId;
}

try {
    $pdo = database();
    ensureSchema($pdo);
    ensureSecuritySchema($pdo);
} catch (Throwable $error) {
    error_log('[mt_project] API/schema bootstrap failed: ' . $error->getMessage());
    if (isset($_GET['action']) || isset($_POST['action'])) {
        jsonResponse(['success' => false, 'message' => 'Database startup failed while checking the schema. The server log contains the cause.'], 500);
    }
    $databaseError = $error->getMessage();
    $pdo = null;
}

$action = $_GET['action'] ?? $_POST['action'] ?? '';
if ($action !== '') {
    enforceSameOriginPost();
    if (!$pdo instanceof PDO) {
        jsonResponse(['success' => false, 'message' => 'Database connection is unavailable. Confirm MySQL is running and config/database.php is correct.'], 500);
    }

    requireLogin($pdo);
    requireActionPermission($pdo, (string)$action);

    try {
        if ($action === 'get_ui_preference') {
            $scope=trim((string)($_GET['scope']??''));$key=trim((string)($_GET['key']??''));
            if(!preg_match('/^[a-z][a-z0-9_.:-]{0,79}$/',$scope)||!preg_match('/^[a-z][a-z0-9_.:-]{0,79}$/',$key))jsonResponse(['success'=>false,'message'=>'Invalid preference scope or key.'],422);
            $stmt=$pdo->prepare('SELECT preference_value,updated_at FROM mt_ui_preferences WHERE user_id=:user AND scope_key=:scope AND preference_key=:key LIMIT 1');
            $stmt->execute(['user'=>currentOwnerId(),'scope'=>$scope,'key'=>$key]);$row=$stmt->fetch();
            $value=$row?json_decode((string)$row['preference_value'],true):null;
            jsonResponse(['success'=>true,'value'=>$value,'updated_at'=>$row['updated_at']??null]);
        }

        if ($action === 'save_ui_preference' && $_SERVER['REQUEST_METHOD']==='POST') {
            $scope=trim((string)($_POST['scope']??''));$key=trim((string)($_POST['key']??''));$raw=(string)($_POST['value']??'');
            if(!preg_match('/^[a-z][a-z0-9_.:-]{0,79}$/',$scope)||!preg_match('/^[a-z][a-z0-9_.:-]{0,79}$/',$key))jsonResponse(['success'=>false,'message'=>'Invalid preference scope or key.'],422);
            if($raw===''||strlen($raw)>65536)jsonResponse(['success'=>false,'message'=>'Preference data is empty or too large.'],422);
            try{$value=json_decode($raw,true,32,JSON_THROW_ON_ERROR);}catch(JsonException){jsonResponse(['success'=>false,'message'=>'Preference data must be valid JSON.'],422);}
            if(!is_array($value))jsonResponse(['success'=>false,'message'=>'Preference data must be a JSON object or array.'],422);
            $stored=json_encode($value,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR);
            $stmt=$pdo->prepare('INSERT INTO mt_ui_preferences(user_id,scope_key,preference_key,preference_value) VALUES(:user,:scope,:key,:value) ON DUPLICATE KEY UPDATE preference_value=VALUES(preference_value),updated_at=CURRENT_TIMESTAMP');
            $stmt->execute(['user'=>currentOwnerId(),'scope'=>$scope,'key'=>$key,'value'=>$stored]);
            jsonResponse(['success'=>true,'message'=>'Preference saved.']);
        }

        if ($action === 'get_reminder_data') {
            $userId=currentOwnerId();$zone=new DateTimeZone('Asia/Dhaka');$nowDate=new DateTimeImmutable('now',$zone);$now=$nowDate->format('Y-m-d H:i:s');$visibleUntil=$nowDate->add(new DateInterval('PT30M'))->format('Y-m-d H:i:s');$newIds=[];
            $pdo->beginTransaction();
            $dueQuery=$pdo->prepare("SELECT * FROM mt_reminders WHERE user_id=:user AND status='open' AND notified_at IS NULL AND due_at<=:now ORDER BY due_at,id LIMIT 100 FOR UPDATE");
            $dueQuery->execute(['user'=>$userId,'now'=>$now]);
            foreach($dueQuery->fetchAll() as $reminder){
                $add=$pdo->prepare('INSERT INTO mt_reminder_notifications(user_id,reminder_id,title,details,due_at) VALUES(:user,:reminder,:title,:details,:due)');
                $add->execute(['user'=>$userId,'reminder'=>(int)$reminder['id'],'title'=>$reminder['title'],'details'=>$reminder['details'],'due'=>$reminder['due_at']]);$newIds[]=(int)$pdo->lastInsertId();
                $pdo->prepare('UPDATE mt_reminders SET notified_at=:now WHERE id=:id AND user_id=:user')->execute(['now'=>$now,'id'=>(int)$reminder['id'],'user'=>$userId]);
                reminderNextOccurrence($pdo,$reminder);
            }
            $pdo->commit();
            $q=$pdo->prepare("SELECT id,title,details,due_at,repeat_rule,status,created_at,is_important,is_checked FROM mt_reminders WHERE user_id=:user AND status='open' AND (due_at IS NULL OR due_at<=:visible_until) ORDER BY is_important DESC,(due_at IS NOT NULL),due_at,id LIMIT 100");$q->execute(['user'=>$userId,'visible_until'=>$visibleUntil]);$reminders=$q->fetchAll();
            $q=$pdo->prepare("SELECT id,title,details,due_at,repeat_rule,is_important,is_checked FROM mt_reminders WHERE user_id=:user AND status='open' AND due_at IS NOT NULL AND due_at>:visible_until ORDER BY due_at,id LIMIT 100");$q->execute(['user'=>$userId,'visible_until'=>$visibleUntil]);$upcoming=$q->fetchAll();
            $historyQuery=$pdo->prepare('SELECT id,reminder_id,title,details,due_at,repeat_rule,completed_at,completion_comment FROM mt_reminder_history WHERE user_id=:user ORDER BY completed_at DESC,id DESC LIMIT 100');$historyQuery->execute(['user'=>$userId]);$history=$historyQuery->fetchAll();
            $q=$pdo->prepare('SELECT id,reminder_id,title,details,due_at,is_read,created_at FROM mt_reminder_notifications WHERE user_id=:user AND is_read=0 ORDER BY id DESC');$q->execute(['user'=>$userId]);$notifications=$q->fetchAll();
            $q=$pdo->prepare('SELECT id,reminder_id,title,details,due_at,is_read,created_at FROM mt_reminder_notifications WHERE user_id=:user AND is_read=1 ORDER BY id DESC LIMIT 20');$q->execute(['user'=>$userId]);$notifications=array_merge($notifications,$q->fetchAll());usort($notifications,static fn(array $a,array $b):int=>(int)$b['id']<=>(int)$a['id']);
            $q=$pdo->prepare('SELECT COUNT(*) FROM mt_reminder_notifications WHERE user_id=:user AND is_read=0');$q->execute(['user'=>$userId]);$unread=(int)$q->fetchColumn();
            $newNotifications=[];if($newIds){$marks=implode(',',array_fill(0,count($newIds),'?'));$q=$pdo->prepare("SELECT id,reminder_id,title,details,due_at,is_read,created_at FROM mt_reminder_notifications WHERE user_id=? AND id IN ($marks) ORDER BY id DESC");$q->execute(array_merge([$userId],$newIds));$newNotifications=$q->fetchAll();}
            jsonResponse(['success'=>true,'reminders'=>$reminders,'upcoming'=>$upcoming,'history'=>$history,'notifications'=>$notifications,'new_notifications'=>$newNotifications,'unread_count'=>$unread,'server_now'=>$now]);
        }
        if ($action === 'save_reminder' && $_SERVER['REQUEST_METHOD']==='POST') {
            $userId=currentOwnerId();$id=(int)($_POST['id']??0);$title=trim((string)($_POST['title']??''));$details=trim((string)($_POST['details']??''));$dueInput=trim((string)($_POST['due_at']??''));$rule=(string)($_POST['repeat_rule']??'once');$important=(int)($_POST['is_important']??0)===1?1:0;
            if($title===''||mb_strlen($title)>190)jsonResponse(['success'=>false,'message'=>'Enter a reminder title up to 190 characters.'],422);
            if(mb_strlen($details)>4000)jsonResponse(['success'=>false,'message'=>'Reminder details must be 4,000 characters or fewer.'],422);
            if(!in_array($rule,['once','daily','weekly'],true))jsonResponse(['success'=>false,'message'=>'Choose a valid repeat schedule.'],422);
            $dueValue=null;
            if($dueInput!==''){
                $dueValue=str_replace('T',' ',$dueInput);if(preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/',$dueValue))$dueValue.=':00';
                $zone=new DateTimeZone('Asia/Dhaka');$due=DateTimeImmutable::createFromFormat('Y-m-d H:i:s',$dueValue,$zone);$errors=DateTimeImmutable::getLastErrors();
                if(!$due||($errors&&($errors['warning_count']||$errors['error_count']))||$due->format('Y-m-d H:i:s')!==$dueValue)jsonResponse(['success'=>false,'message'=>'Enter a valid reminder date and time.'],422);
            } else {$rule='once';}
            if($id){$q=$pdo->prepare('SELECT id FROM mt_reminders WHERE id=:id AND user_id=:user');$q->execute(['id'=>$id,'user'=>$userId]);if(!$q->fetchColumn())jsonResponse(['success'=>false,'message'=>'Reminder not found.'],404);$pdo->prepare("UPDATE mt_reminders SET title=:title,details=:details,due_at=:due,repeat_rule=:rule,is_important=:important,notified_at=NULL WHERE id=:id AND user_id=:user AND status='open'")->execute(['title'=>$title,'details'=>$details?:null,'due'=>$dueValue,'rule'=>$rule,'important'=>$important,'id'=>$id,'user'=>$userId]);}
            else{$pdo->prepare('INSERT INTO mt_reminders(user_id,title,details,due_at,repeat_rule,is_important) VALUES(:user,:title,:details,:due,:rule,:important)')->execute(['user'=>$userId,'title'=>$title,'details'=>$details?:null,'due'=>$dueValue,'rule'=>$rule,'important'=>$important]);$id=(int)$pdo->lastInsertId();}
            jsonResponse(['success'=>true,'id'=>$id]);
        }
        if ($action === 'complete_reminder' && $_SERVER['REQUEST_METHOD']==='POST') {
            $userId=currentOwnerId();$id=(int)($_POST['id']??0);$comment=trim((string)($_POST['comment']??''));
            if(mb_strlen($comment)>4000)jsonResponse(['success'=>false,'message'=>'Completion note must be 4,000 characters or fewer.'],422);
            $pdo->beginTransaction();$q=$pdo->prepare("SELECT * FROM mt_reminders WHERE id=:id AND user_id=:user AND status='open' FOR UPDATE");$q->execute(['id'=>$id,'user'=>$userId]);$reminder=$q->fetch();if(!$reminder){$pdo->rollBack();jsonResponse(['success'=>false,'message'=>'Reminder not found.'],404);}
            $now=(new DateTimeImmutable('now',new DateTimeZone('Asia/Dhaka')))->format('Y-m-d H:i:s');
            $historyInsert=$pdo->prepare('INSERT INTO mt_reminder_history(user_id,reminder_id,title,details,due_at,repeat_rule,completed_at,completion_comment) VALUES(:user,:reminder,:title,:details,:due,:rule,:completed,:comment)');
            $historyInsert->execute(['user'=>$userId,'reminder'=>$id,'title'=>$reminder['title'],'details'=>$reminder['details'],'due'=>$reminder['due_at'],'rule'=>$reminder['repeat_rule'],'completed'=>$now,'comment'=>$comment!==''?$comment:null]);
            $pdo->prepare("UPDATE mt_reminders SET status='completed',completed_at=:now WHERE id=:id AND user_id=:user")->execute(['now'=>$now,'id'=>$id,'user'=>$userId]);reminderNextOccurrence($pdo,$reminder);$pdo->commit();jsonResponse(['success'=>true]);
        }
        if ($action === 'toggle_reminder_important' && $_SERVER['REQUEST_METHOD']==='POST') {
            $id=(int)($_POST['id']??0);$important=(int)($_POST['is_important']??0)===1?1:0;
            $q=$pdo->prepare("UPDATE mt_reminders SET is_important=:important WHERE id=:id AND user_id=:user AND status='open'");$q->execute(['important'=>$important,'id'=>$id,'user'=>currentOwnerId()]);
            if(!$q->rowCount()){$check=$pdo->prepare("SELECT id FROM mt_reminders WHERE id=:id AND user_id=:user AND status='open'");$check->execute(['id'=>$id,'user'=>currentOwnerId()]);if(!$check->fetchColumn())jsonResponse(['success'=>false,'message'=>'Reminder not found.'],404);}
            jsonResponse(['success'=>true]);
        }
        if ($action === 'toggle_reminder_check' && $_SERVER['REQUEST_METHOD']==='POST') {
            $id=(int)($_POST['id']??0);$checked=(int)($_POST['is_checked']??0)===1?1:0;
            $q=$pdo->prepare("UPDATE mt_reminders SET is_checked=:checked WHERE id=:id AND user_id=:user AND status='open'");$q->execute(['checked'=>$checked,'id'=>$id,'user'=>currentOwnerId()]);
            if(!$q->rowCount()){$check=$pdo->prepare("SELECT id FROM mt_reminders WHERE id=:id AND user_id=:user AND status='open'");$check->execute(['id'=>$id,'user'=>currentOwnerId()]);if(!$check->fetchColumn())jsonResponse(['success'=>false,'message'=>'Task not found.'],404);}
            jsonResponse(['success'=>true,'is_checked'=>$checked]);
        }
        if ($action === 'delete_reminder' && $_SERVER['REQUEST_METHOD']==='POST') {
            $id=(int)($_POST['id']??0);$userId=currentOwnerId();$nextQuery=$pdo->prepare('SELECT next_reminder_id FROM mt_reminders WHERE id=:id AND user_id=:user');$deleteIds=[];$seen=[];
            while($id>0&&!isset($seen[$id])){$seen[$id]=true;$nextQuery->execute(['id'=>$id,'user'=>$userId]);$next=$nextQuery->fetchColumn();if($next===false){if(!$deleteIds)jsonResponse(['success'=>false,'message'=>'Reminder not found.'],404);break;}$deleteIds[]=$id;$id=(int)$next;}
            if($deleteIds){$marks=implode(',',array_fill(0,count($deleteIds),'?'));$pdo->prepare("DELETE FROM mt_reminders WHERE user_id=? AND id IN ($marks)")->execute(array_merge([$userId],$deleteIds));}jsonResponse(['success'=>true]);
        }
        if ($action === 'mark_reminder_read' && $_SERVER['REQUEST_METHOD']==='POST') {
            $pdo->prepare('UPDATE mt_reminder_notifications SET is_read=1,read_at=NOW() WHERE id=:id AND user_id=:user')->execute(['id'=>(int)($_POST['id']??0),'user'=>currentOwnerId()]);jsonResponse(['success'=>true]);
        }
        if (in_array($action, ['list_users', 'save_user', 'save_user_permissions', 'delete_user', 'set_user_active', 'list_user_data_access', 'save_user_data_access', 'save_company_profile', 'list_receiving_methods', 'save_receiving_method', 'delete_receiving_method'], true)) {
            requireAdmin($pdo);
            if ($action === 'list_receiving_methods' && $_SERVER['REQUEST_METHOD'] === 'GET') {
                jsonResponse(['success'=>true]+listCompanyReceivingMethods($pdo));
            }
            if ($action === 'save_receiving_method' && $_SERVER['REQUEST_METHOD'] === 'POST') {
                try { $id=saveCompanyReceivingMethod($pdo,$_POST); }
                catch (InvalidArgumentException $error) { jsonResponse(['success'=>false,'message'=>$error->getMessage()],422); }
                jsonResponse(['success'=>true,'id'=>$id,'message'=>'Payment method saved.']);
            }
            if ($action === 'delete_receiving_method' && $_SERVER['REQUEST_METHOD'] === 'POST') {
                $id=filter_var($_POST['id']??null,FILTER_VALIDATE_INT);
                if (!$id || $id<1) jsonResponse(['success'=>false,'message'=>'Invalid payment method ID.'],422);
                $pdo->prepare('DELETE FROM mt_company_receiving_methods WHERE id=?')->execute([$id]);
                jsonResponse(['success'=>true,'message'=>'Payment method deleted.']);
            }
            if ($action === 'save_company_profile' && $_SERVER['REQUEST_METHOD'] === 'POST') {
                $companyName=trim((string)($_POST['company_name']??''));$address=trim((string)($_POST['address']??''));$phone=trim((string)($_POST['phone']??''));$email=trim((string)($_POST['email']??''));
                if($companyName===''||mb_strlen($companyName)>190)jsonResponse(['success'=>false,'message'=>'Enter a company name up to 190 characters.'],422);
                if(mb_strlen($address)>1000||mb_strlen($phone)>60||mb_strlen($email)>190)jsonResponse(['success'=>false,'message'=>'One or more company profile fields are too long.'],422);
                if($email!==''&&!filter_var($email,FILTER_VALIDATE_EMAIL))jsonResponse(['success'=>false,'message'=>'Enter a valid company email address.'],422);
                $oldProfile=appCompanyProfile($pdo);$logoPath=$oldProfile['logo_path'];$savedLogoPath='';
                if(!empty($_POST['remove_logo']))$logoPath='';
                $upload=$_FILES['company_logo']??null;
                if($upload&&($upload['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_NO_FILE){
                    if(($upload['error']??UPLOAD_ERR_OK)!==UPLOAD_ERR_OK)jsonResponse(['success'=>false,'message'=>'The logo upload did not complete.'],422);
                    if((int)$upload['size']>5*1024*1024)jsonResponse(['success'=>false,'message'=>'The logo file must be 5 MB or smaller.'],422);
                    $imageInfo=@getimagesize($upload['tmp_name']);$mime=(string)($imageInfo['mime']??'');
                    $extensions=['image/png'=>'png','image/jpeg'=>'jpg','image/webp'=>'webp'];
                    if(!$imageInfo||!isset($extensions[$mime]))jsonResponse(['success'=>false,'message'=>'Upload a valid PNG, JPG, or WebP image.'],422);
                    $logoDirectory=__DIR__.'/assets/uploads/company-logos';
                    if(!is_dir($logoDirectory)&&!mkdir($logoDirectory,0755,true)&&!is_dir($logoDirectory))jsonResponse(['success'=>false,'message'=>'Could not create the company logo folder.'],500);
                    $fileName='company-logo-'.bin2hex(random_bytes(12)).'.'.$extensions[$mime];
                    if(!move_uploaded_file($upload['tmp_name'],$logoDirectory.'/'.$fileName))jsonResponse(['success'=>false,'message'=>'Could not save the uploaded logo.'],500);
                    $savedLogoPath='assets/uploads/company-logos/'.$fileName;$logoPath=$savedLogoPath;
                }
                $values=['company_name'=>$companyName,'address'=>$address,'phone'=>$phone,'email'=>$email,'logo_path'=>$logoPath];
                try{
                    $pdo->beginTransaction();$save=$pdo->prepare('INSERT INTO mt_app_settings (setting_key,setting_value) VALUES (:setting_key,:setting_value) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)');
                    foreach($values as $key=>$value)$save->execute(['setting_key'=>$key,'setting_value'=>$value]);$pdo->commit();
                }catch(Throwable $error){if($pdo->inTransaction())$pdo->rollBack();if($savedLogoPath&&is_file(__DIR__.'/'.$savedLogoPath))@unlink(__DIR__.'/'.$savedLogoPath);throw $error;}
                if($oldProfile['logo_path']!==$logoPath&&preg_match('#^assets/uploads/company-logos/company-logo-[a-f0-9]{24}\.(png|jpg|webp)$#',$oldProfile['logo_path'])){$oldFile=__DIR__.'/'.$oldProfile['logo_path'];if(is_file($oldFile))@unlink($oldFile);}
                jsonResponse(['success'=>true,'message'=>'Company profile saved.','profile'=>$values]);
            }
            if ($action === 'list_users') {
                $users = $pdo->query('SELECT id,username,is_admin,is_active,created_at FROM mt_users ORDER BY is_admin DESC,username')->fetchAll();
                $permissionRows = $pdo->query('SELECT user_id,module_key,can_view,can_add,can_edit,can_delete FROM mt_user_permissions')->fetchAll();
                $permissions = [];
                foreach ($permissionRows as $permission) $permissions[(int)$permission['user_id']][$permission['module_key']] = $permission;
                foreach ($users as &$account) $account['permissions'] = $permissions[(int)$account['id']] ?? [];
                unset($account);
                jsonResponse(['success' => true, 'users' => $users, 'modules' => appModules()]);
            }
            if ($action === 'save_user' && $_SERVER['REQUEST_METHOD'] === 'POST') {
                $id = (int)($_POST['id'] ?? 0); $username = trim((string)($_POST['username'] ?? '')); $password = (string)($_POST['password'] ?? '');
                if ($username === '' || mb_strlen($username) > 80) jsonResponse(['success'=>false,'message'=>'Enter a username up to 80 characters.'],422);
                if ($id < 1 && $password === '') jsonResponse(['success'=>false,'message'=>'Set an initial password for the new user.'],422);
                if ($password !== '' && mb_strlen($password, 'UTF-8') < 12) jsonResponse(['success'=>false,'message'=>'Passwords must be at least 12 characters long.'],422);
                if ($password !== '' && mb_strlen($password, 'UTF-8') > 256) jsonResponse(['success'=>false,'message'=>'Passwords must be 256 characters or fewer.'],422);
                if ($id > 0) {
                    $stmt = $pdo->prepare('UPDATE mt_users SET username=:username,is_active=:active WHERE id=:id AND is_admin=0');
                    $stmt->execute(['username'=>$username,'active'=>isset($_POST['is_active'])?1:0,'id'=>$id]);
                    if ($password !== '') $pdo->prepare('UPDATE mt_users SET password_hash=:hash,session_version=session_version+1 WHERE id=:id AND is_admin=0')->execute(['hash'=>password_hash($password,PASSWORD_DEFAULT),'id'=>$id]);
                } else {
                    $stmt = $pdo->prepare('INSERT INTO mt_users (username,password_hash,is_admin,is_active) VALUES (:username,:hash,0,1)');
                    $stmt->execute(['username'=>$username,'hash'=>password_hash($password,PASSWORD_DEFAULT)]); $id=(int)$pdo->lastInsertId();
                }
                jsonResponse(['success'=>true,'message'=>'User saved.','id'=>$id]);
            }
            if ($action === 'save_user_permissions' && $_SERVER['REQUEST_METHOD'] === 'POST') {
                $userId=(int)($_POST['user_id']??0); $permissions=json_decode((string)($_POST['permissions']??''),true);
                $userQuery=$pdo->prepare('SELECT is_admin FROM mt_users WHERE id=:id');$userQuery->execute(['id'=>$userId]);$target=$userQuery->fetch();
                if(!$target||(int)$target['is_admin']===1||!is_array($permissions))jsonResponse(['success'=>false,'message'=>'Choose a valid non-admin user.'],422);
                $upsert=$pdo->prepare('INSERT INTO mt_user_permissions (user_id,module_key,can_view,can_add,can_edit,can_delete) VALUES (:user_id,:module,:can_view,:can_add,:can_edit,:can_delete) ON DUPLICATE KEY UPDATE can_view=VALUES(can_view),can_add=VALUES(can_add),can_edit=VALUES(can_edit),can_delete=VALUES(can_delete)');
                foreach(appModules() as $module=>$label){$row=$permissions[$module]??[];$view=!empty($row['view'])?1:0;$upsert->execute(['user_id'=>$userId,'module'=>$module,'can_view'=>$view,'can_add'=>$view&&!empty($row['add'])?1:0,'can_edit'=>$view&&!empty($row['edit'])?1:0,'can_delete'=>$view&&!empty($row['delete'])?1:0]);}
                jsonResponse(['success'=>true,'message'=>'Permissions updated.']);
            }
            if ($action === 'delete_user' && $_SERVER['REQUEST_METHOD'] === 'POST') {
                $userId=(int)($_POST['id']??0);$stmt=$pdo->prepare('DELETE FROM mt_users WHERE id=:id AND is_admin=0');$stmt->execute(['id'=>$userId]);
                jsonResponse(['success'=>$stmt->rowCount()>0,'message'=>$stmt->rowCount()>0?'User deleted.':'Admin accounts cannot be deleted.']);
            }
            if ($action === 'set_user_active' && $_SERVER['REQUEST_METHOD'] === 'POST') {
                $userId=(int)($_POST['id']??0);$active=(int)($_POST['is_active']??0)===1?1:0;
                $stmt=$pdo->prepare('UPDATE mt_users SET is_active=:active WHERE id=:id AND is_admin=0');$stmt->execute(['active'=>$active,'id'=>$userId]);
                jsonResponse(['success'=>$stmt->rowCount()>0,'message'=>$stmt->rowCount()>0?($active?'User access restored.':'User access suspended.'):'Admin accounts cannot be suspended.']);
            }
            if ($action === 'list_user_data_access') {
                $granteeId=(int)($_GET['user_id']??0);$ownerId=(int)($_GET['owner_id']??0);
                $target=$pdo->prepare('SELECT is_admin FROM mt_users WHERE id=:id AND is_active=1');$target->execute(['id'=>$granteeId]);$grantee=$target->fetch();
                $owner=$pdo->prepare('SELECT id FROM mt_users WHERE id=:id AND is_active=1');$owner->execute(['id'=>$ownerId]);
                if(!$grantee||(int)$grantee['is_admin']===1||!$owner->fetchColumn()||$granteeId===$ownerId)jsonResponse(['success'=>false,'message'=>'Choose an active user and a different data owner.'],422);
                $stmt=$pdo->prepare('SELECT module_key,can_view,can_edit,can_delete FROM mt_user_data_access WHERE grantee_id=:grantee AND owner_id=:owner');
                $stmt->execute(['grantee'=>$granteeId,'owner'=>$ownerId]);$access=[];
                foreach($stmt->fetchAll() as $row)$access[$row['module_key']]=$row;
                jsonResponse(['success'=>true,'access'=>$access,'modules'=>appModules()]);
            }
            if ($action === 'save_user_data_access' && $_SERVER['REQUEST_METHOD'] === 'POST') {
                $granteeId=(int)($_POST['user_id']??0);$ownerId=(int)($_POST['owner_id']??0);$permissions=json_decode((string)($_POST['permissions']??''),true);
                $target=$pdo->prepare('SELECT is_admin FROM mt_users WHERE id=:id AND is_active=1');$target->execute(['id'=>$granteeId]);$grantee=$target->fetch();
                $owner=$pdo->prepare('SELECT id FROM mt_users WHERE id=:id AND is_active=1');$owner->execute(['id'=>$ownerId]);
                if(!$grantee||(int)$grantee['is_admin']===1||!$owner->fetchColumn()||$granteeId===$ownerId||!is_array($permissions))jsonResponse(['success'=>false,'message'=>'Choose an active user, a different data owner, and valid permissions.'],422);
                $pdo->beginTransaction();
                try{
                    $delete=$pdo->prepare('DELETE FROM mt_user_data_access WHERE grantee_id=:grantee AND owner_id=:owner');$delete->execute(['grantee'=>$granteeId,'owner'=>$ownerId]);
                    $save=$pdo->prepare('INSERT INTO mt_user_data_access (grantee_id,owner_id,module_key,can_view,can_edit,can_delete) VALUES (:grantee,:owner,:module,:view,:edit,:delete)');
                    foreach(appModules() as $module=>$label){$row=$permissions[$module]??[];$view=!empty($row['view'])?1:0;$edit=$view&&!empty($row['edit'])?1:0;$deleteAllowed=$view&&!empty($row['delete'])?1:0;if($view||$edit||$deleteAllowed)$save->execute(['grantee'=>$granteeId,'owner'=>$ownerId,'module'=>$module,'view'=>$view,'edit'=>$edit,'delete'=>$deleteAllowed]);}
                    $pdo->commit();
                }catch(Throwable $error){if($pdo->inTransaction())$pdo->rollBack();throw $error;}
                jsonResponse(['success'=>true,'message'=>'Data access permissions saved.']);
            }
        }

        if ($action === 'get_company_profile') {
            jsonResponse(['success'=>true,'profile'=>appCompanyProfile($pdo)]);
        }

        if ($action === 'search_companies') {
            $term = trim((string)($_GET['q'] ?? ''));
            if ($term === '') {
                jsonResponse(['success' => true, 'companies' => []]);
            }
            $stmt = $pdo->prepare('SELECT id, company_name FROM companies WHERE ' . recordOwnerWhere('companies') . ' AND LOWER(company_name) LIKE LOWER(:term) ORDER BY company_name LIMIT 10');
            $stmt->execute(['term' => '%' . $term . '%']);
            jsonResponse(['success' => true, 'companies' => $stmt->fetchAll()]);
        }

        if ($action === 'list_companies') {
            $stmt = $pdo->query('SELECT id, company_name FROM companies WHERE ' . recordOwnerWhere('companies') . ' ORDER BY company_name');
            jsonResponse(['success' => true, 'companies' => $stmt->fetchAll()]);
        }

        if ($action === 'list_company_directory') {
            $editFlag = recordEditFlagSql('co', 'clients');
            $stmt = $pdo->query('SELECT co.id,co.company_name,co.contact_person,co.phone,co.email,co.address,co.website,co.notes,co.created_by,' . $editFlag . ' FROM companies co ORDER BY co.company_name,co.id');
            jsonResponse(['success' => true, 'companies' => $stmt->fetchAll()]);
        }

        if ($action === 'update_company' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            $id=(int)($_POST['id']??0);
            $name=trim((string)($_POST['company_name']??''));
            $contact=trim((string)($_POST['contact_person']??''));
            $phone=trim((string)($_POST['phone']??''));
            $email=trim((string)($_POST['email']??''));
            $address=trim((string)($_POST['address']??''));
            $website=trim((string)($_POST['website']??''));
            $notes=trim((string)($_POST['notes']??''));
            if($id<1||$name==='')jsonResponse(['success'=>false,'message'=>'Enter a company name.'],422);
            if(mb_strlen($name)>190||mb_strlen($contact)>150||mb_strlen($phone)>40||mb_strlen($email)>190||mb_strlen($address)>1000||mb_strlen($website)>255||mb_strlen($notes)>4000)jsonResponse(['success'=>false,'message'=>'One or more company fields are too long.'],422);
            if($email!==''&&!filter_var($email,FILTER_VALIDATE_EMAIL))jsonResponse(['success'=>false,'message'=>'Enter a valid email address.'],422);
            if($website!==''&&!filter_var($website,FILTER_VALIDATE_URL))jsonResponse(['success'=>false,'message'=>'Enter a valid website URL.'],422);
            if(!appCan($pdo,'clients','edit'))jsonResponse(['success'=>false,'message'=>'You do not have permission to edit companies.'],403);
            $ownerQuery=$pdo->prepare('SELECT created_by FROM companies WHERE id=:id LIMIT 1');$ownerQuery->execute(['id'=>$id]);$owner=$ownerQuery->fetchColumn();
            if($owner===false)jsonResponse(['success'=>false,'message'=>'Company not found.'],404);
            $user=currentAppUser();
            if((int)($user['is_admin']??0)!==1&&(int)$owner!==(int)$user['id']){
                $shared=$pdo->prepare('SELECT 1 FROM mt_user_data_access WHERE grantee_id=:grantee AND owner_id=:owner AND module_key=\'clients\' AND can_view=1 AND can_edit=1 LIMIT 1');
                $shared->execute(['grantee'=>(int)$user['id'],'owner'=>(int)$owner]);
                if(!$shared->fetchColumn())jsonResponse(['success'=>false,'message'=>'You do not have edit access to this company.'],403);
            }
            $duplicate=$pdo->prepare('SELECT id FROM companies WHERE company_name=:name AND created_by=:owner AND id<>:id LIMIT 1');
            $duplicate->execute(['name'=>$name,'owner'=>(int)$owner,'id'=>$id]);
            if($duplicate->fetchColumn())jsonResponse(['success'=>false,'message'=>'A company with this name already exists.'],409);
            $update=$pdo->prepare('UPDATE companies SET company_name=:name,contact_person=:contact,phone=:phone,email=:email,address=:address,website=:website,notes=:notes WHERE id=:id');
            $update->execute(['name'=>$name,'contact'=>$contact?:null,'phone'=>$phone?:null,'email'=>$email?:null,'address'=>$address?:null,'website'=>$website?:null,'notes'=>$notes?:null,'id'=>$id]);
            jsonResponse(['success'=>true,'message'=>'Company details updated.']);
        }

        if ($action === 'save_company' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            $name = trim((string)($_POST['company_name'] ?? ''));
            if ($name === '') {
                jsonResponse(['success' => false, 'message' => 'Company name is required.'], 422);
            }

            $stmt = $pdo->prepare('SELECT id FROM companies WHERE ' . recordOwnerWhere('companies') . ' AND company_name = :name LIMIT 1');
            $stmt->execute(['name' => $name]);
            $existingId = $stmt->fetchColumn();
            if ($existingId) {
                jsonResponse(['success' => false, 'message' => 'This company is already saved. Search for it and select it.', 'existing_id' => (int)$existingId], 409);
            }

            $stmt = $pdo->prepare('INSERT INTO companies (company_name, contact_person, phone, email, address, website, notes, created_by)
                VALUES (:company_name, :contact_person, :phone, :email, :address, :website, :notes, :created_by)');
            $stmt->execute([
                'company_name' => $name,
                'contact_person' => trim((string)($_POST['contact_person'] ?? '')) ?: null,
                'phone' => trim((string)($_POST['phone'] ?? '')) ?: null,
                'email' => trim((string)($_POST['email'] ?? '')) ?: null,
                'address' => trim((string)($_POST['address'] ?? '')) ?: null,
                'website' => trim((string)($_POST['website'] ?? '')) ?: null,
                'notes' => trim((string)($_POST['notes'] ?? '')) ?: null,
                'created_by' => currentOwnerId(),
            ]);
            jsonResponse(['success' => true, 'company' => ['id' => (int)$pdo->lastInsertId(), 'company_name' => $name], 'message' => 'Company saved and selected.']);
        }

        if ($action === 'save_customer' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            $name = trim((string)($_POST['customer_name'] ?? ''));
            $email = trim((string)($_POST['email'] ?? ''));
            if ($name === '') {
                jsonResponse(['success' => false, 'message' => 'Customer name is required.'], 422);
            }
            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                jsonResponse(['success' => false, 'message' => 'Enter a valid email address.'], 422);
            }

            $companyId = (int)($_POST['company_id'] ?? 0);
            if ($companyId < 1) {
                jsonResponse(['success' => false, 'message' => 'Search for a saved company or add a new company before saving this customer.'], 422);
            }
            $stmt = $pdo->prepare('SELECT id FROM companies WHERE id = :id AND ' . recordOwnerWhere('companies'));
            $stmt->execute(['id' => $companyId]);
            if (!$stmt->fetchColumn()) {
                jsonResponse(['success' => false, 'message' => 'Selected company was not found. Please search and select it again.'], 422);
            }

            $values = [
                'customer_name' => $name,
                'designation' => trim((string)($_POST['designation'] ?? '')) ?: null,
                'company_id' => $companyId,
                'phone' => trim((string)($_POST['phone'] ?? '')) ?: null,
                'alternate_phone' => trim((string)($_POST['alternate_phone'] ?? '')) ?: null,
                'email' => $email ?: null,
                'notes' => trim((string)($_POST['notes'] ?? '')) ?: null,
            ];
            $id = (int)($_POST['id'] ?? 0);
            if ($id > 0) {
                if (!canEditAppRecord($pdo, 'clients', $id)) jsonResponse(['success'=>false,'message'=>'You do not have edit access to this client.'],403);
                $stmt = $pdo->prepare('UPDATE customers SET customer_name=:customer_name, designation=:designation, company_id=:company_id, phone=:phone, alternate_phone=:alternate_phone, email=:email, notes=:notes WHERE id=:id AND ' . recordEditWhere('customers'));
                $values['id'] = $id;
                $stmt->execute($values);
                jsonResponse(['success' => true, 'id'=>$id, 'message' => 'Customer updated successfully.']);
            }
            $stmt = $pdo->prepare('INSERT INTO customers (customer_name, designation, company_id, phone, alternate_phone, email, notes, created_by)
                VALUES (:customer_name, :designation, :company_id, :phone, :alternate_phone, :email, :notes, :created_by)');
            $values['created_by'] = currentOwnerId();
            $stmt->execute($values);
            jsonResponse(['success' => true, 'id'=>(int)$pdo->lastInsertId(), 'message' => 'Customer saved successfully.']);
        }

        if ($action === 'get_customer') {
            $stmt = $pdo->prepare('SELECT c.id, c.customer_name, c.designation, c.company_id, co.company_name, c.phone, c.alternate_phone, c.email, c.notes, ' . recordEditFlagSql('c','clients') . ', ' . recordDeleteFlagSql('c') . '
                FROM customers c INNER JOIN companies co ON co.id=c.company_id WHERE c.id=:id AND ' . recordOwnerWhere('c') . ' LIMIT 1');
            $stmt->execute(['id' => (int)($_GET['id'] ?? 0)]);
            $customer = $stmt->fetch();
            if (!$customer) jsonResponse(['success' => false, 'message' => 'Client not found.'], 404);
            jsonResponse(['success' => true, 'customer' => $customer]);
        }

        if ($action === 'list_customers') {
            $term = trim((string)($_GET['q'] ?? ''));
            $stmt = $pdo->prepare('SELECT c.id, c.customer_name, c.designation, c.company_id, co.company_name, c.phone, c.alternate_phone, c.email, c.notes, c.created_at, ' . recordEditFlagSql('c','clients') . ', ' . recordDeleteFlagSql('c') . '
                FROM customers c INNER JOIN companies co ON co.id=c.company_id
                WHERE ' . recordOwnerWhere('c') . ' AND (c.customer_name LIKE :name_term OR c.designation LIKE :designation_term OR co.company_name LIKE :company_term OR c.phone LIKE :phone_term OR c.email LIKE :email_term)
                ORDER BY c.customer_name LIMIT 500');
            $likeTerm = '%' . $term . '%';
            $stmt->execute(['name_term' => $likeTerm, 'designation_term' => $likeTerm, 'company_term' => $likeTerm, 'phone_term' => $likeTerm, 'email_term' => $likeTerm]);
            jsonResponse(['success' => true, 'customers' => $stmt->fetchAll()]);
        }

        if ($action === 'delete_customer' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            $stmt = $pdo->prepare('DELETE FROM customers WHERE id=:id AND ' . recordOwnerOnlyWhere('customers'));
            $stmt->execute(['id' => (int)($_POST['id'] ?? 0)]);
            jsonResponse(['success' => true, 'message' => 'Customer deleted.']);
        }

        if ($action === 'list_items') {
            $term = trim((string)($_GET['q'] ?? ''));
            $stmt = $pdo->prepare('SELECT id, item_name, description, unit, price, ' . recordEditFlagSql('items','items') . ', ' . recordDeleteFlagSql('items') . '
                FROM items WHERE ' . recordOwnerWhere('items') . ' AND (LOWER(item_name) LIKE LOWER(:item_term) OR LOWER(description) LIKE LOWER(:description_term))
                ORDER BY item_name');
            $likeTerm = '%' . $term . '%';
            $stmt->execute(['item_term' => $likeTerm, 'description_term' => $likeTerm]);
            jsonResponse(['success' => true, 'items' => $stmt->fetchAll()]);
        }

        if ($action === 'save_item' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            $id = (int)($_POST['id'] ?? 0);
            $name = trim((string)($_POST['item_name'] ?? ''));
            $price = trim((string)($_POST['price'] ?? '0'));
            if ($name === '' || !is_numeric($price) || (float)$price < 0) jsonResponse(['success' => false, 'message' => 'Enter an item name and a valid non-negative price.'], 422);
            $values = ['item_name' => $name, 'description' => trim((string)($_POST['description'] ?? '')) ?: null, 'unit' => trim((string)($_POST['unit'] ?? '')) ?: null, 'price' => number_format((float)$price, 2, '.', '')];
            if ($id > 0) {
                if (!canEditAppRecord($pdo, 'items', $id)) jsonResponse(['success'=>false,'message'=>'You do not have edit access to this item.'],403);
                $stmt = $pdo->prepare('UPDATE items SET item_name=:item_name, description=:description, unit=:unit, price=:price WHERE id=:id AND ' . recordEditWhere('items'));
                $values['id'] = $id;
                $stmt->execute($values);
            } else {
                $stmt = $pdo->prepare('INSERT INTO items (item_name,description,unit,price,created_by) VALUES (:item_name,:description,:unit,:price,:created_by)');
                $values['created_by'] = currentOwnerId();
                $stmt->execute($values);
            }
            jsonResponse(['success' => true, 'id'=>$id>0?$id:(int)$pdo->lastInsertId(), 'message' => 'Item saved.']);
        }

        if ($action === 'get_item') {
            $stmt = $pdo->prepare('SELECT id, item_name, description, unit, price, ' . recordEditFlagSql('items','items') . ', ' . recordDeleteFlagSql('items') . ' FROM items WHERE id=:id AND ' . recordOwnerWhere('items') . ' LIMIT 1');
            $stmt->execute(['id' => (int)($_GET['id'] ?? 0)]);
            $item = $stmt->fetch();
            if (!$item) jsonResponse(['success' => false, 'message' => 'Item not found.'], 404);
            jsonResponse(['success' => true, 'item' => $item]);
        }

        if ($action === 'delete_item' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            $stmt = $pdo->prepare('DELETE FROM items WHERE id=:id AND ' . recordOwnerOnlyWhere('items'));
            $stmt->execute(['id' => (int)($_POST['id'] ?? 0)]);
            jsonResponse(['success' => true, 'message' => 'Item deleted.']);
        }

        if ($action === 'list_material_details') {
            $term=trim((string)($_GET['q']??''));$status=(string)($_GET['status']??'active');$where=match($status){'inactive'=>'mat.is_active=0','all'=>'1=1',default=>'mat.is_active=1'};
            $like='%'.$term.'%';$stmt=$pdo->prepare('SELECT mat.id,mat.item_name,mat.description,mat.unit,mat.current_price,mat.is_active,mat.created_at,mat.updated_at,'.recordEditFlagSql('mat','materials_details').','.recordDeleteFlagSql('mat').' FROM mt_requisition_materials mat WHERE '.recordOwnerWhere('mat').' AND '.$where.' AND (mat.item_name LIKE :name OR COALESCE(mat.description,\'\') LIKE :description) ORDER BY mat.is_active DESC,mat.item_name LIMIT 1000');$stmt->execute(['name'=>$like,'description'=>$like]);jsonResponse(['success'=>true,'materials'=>$stmt->fetchAll()]);
        }

        if ($action === 'search_requisition_materials') {
            $term=trim((string)($_GET['q']??''));if($term==='')jsonResponse(['success'=>true,'materials'=>[]]);$like='%'.$term.'%';
            $stmt=$pdo->prepare('SELECT mat.id,mat.item_name,mat.description,mat.unit,mat.current_price FROM mt_requisition_materials mat WHERE mat.is_active=1 AND '.recordOwnerWhere('mat').' AND (mat.item_name LIKE :name OR COALESCE(mat.description,\'\') LIKE :description) ORDER BY (LOWER(mat.item_name)=LOWER(:exact)) DESC,mat.item_name,mat.unit LIMIT 20');$stmt->execute(['name'=>$like,'description'=>$like,'exact'=>$term]);jsonResponse(['success'=>true,'materials'=>$stmt->fetchAll()]);
        }

        if ($action === 'save_material_detail' && $_SERVER['REQUEST_METHOD']==='POST') {
            $id=(int)($_POST['id']??0);$name=trim((string)($_POST['item_name']??''));$description=trim((string)($_POST['description']??''));$unit=trim((string)($_POST['unit']??''));$priceInput=trim((string)($_POST['current_price']??''));$note=trim((string)($_POST['price_note']??''));$effectiveInput=trim((string)($_POST['effective_at']??''));
            if($name===''||mb_strlen($name)>190||mb_strlen($description)>4000||$unit===''||mb_strlen($unit)>60||!is_numeric($priceInput)||(float)$priceInput<0||(float)$priceInput>1000000000||abs((float)$priceInput*100-round((float)$priceInput*100))>1e-7||mb_strlen($note)>500)jsonResponse(['success'=>false,'message'=>'Enter a material name, unit, and valid non-negative price.'],422);
            $effectiveAt=new DateTimeImmutable('now',new DateTimeZone('Asia/Dhaka'));if($effectiveInput!==''){$parsed=DateTimeImmutable::createFromFormat('Y-m-d\\TH:i',$effectiveInput,new DateTimeZone('Asia/Dhaka'));$dateErrors=DateTimeImmutable::getLastErrors();if(!$parsed||($dateErrors!==false&&($dateErrors['warning_count']||$dateErrors['error_count'])))jsonResponse(['success'=>false,'message'=>'Enter a valid effective date and time for this price.'],422);$effectiveAt=$parsed;}
            $price=number_format((float)$priceInput,2,'.','');$owner=currentOwnerId();
            if($id>0){if(!canEditAppRecord($pdo,'materials_details',$id))jsonResponse(['success'=>false,'message'=>'You do not have edit access to this material.'],403);$find=$pdo->prepare('SELECT id,item_name,unit,current_price,created_by FROM mt_requisition_materials WHERE id=:id AND '.recordEditWhere('mat').' LIMIT 1');$find->execute(['id'=>$id]);$old=$find->fetch();if(!$old)jsonResponse(['success'=>false,'message'=>'Material not found or unavailable.'],404);$duplicate=$pdo->prepare('SELECT id FROM mt_requisition_materials WHERE created_by=:owner AND item_name=:name AND unit=:unit AND description_key=:description_key AND id<>:id LIMIT 1');$duplicate->execute(['owner'=>(int)$old['created_by'],'name'=>$name,'unit'=>$unit,'description_key'=>materialDescriptionKey($description),'id'=>$id]);if($duplicate->fetchColumn())jsonResponse(['success'=>false,'message'=>'This material already has a saved rate for the selected unit.'],409);$pdo->beginTransaction();$update=$pdo->prepare('UPDATE mt_requisition_materials mat SET item_name=:name,description=:description,description_key=:description_key,unit=:unit,current_price=:price,is_active=1 WHERE mat.id=:id AND '.recordEditWhere('mat'));$update->execute(['name'=>$name,'description'=>$description?:null,'description_key'=>materialDescriptionKey($description),'unit'=>$unit,'price'=>$price,'id'=>$id]);if((float)$old['current_price']!==(float)$price||(string)$old['unit']!==$unit){$history=$pdo->prepare("INSERT INTO mt_requisition_material_price_history(material_id,old_price,new_price,unit,effective_at,source,changed_by,note) VALUES(:id,:old,:new,:unit,:effective,'manual',:user,:note)");$history->execute(['id'=>$id,'old'=>$old['current_price'],'new'=>$price,'unit'=>$unit,'effective'=>$effectiveAt->format('Y-m-d H:i:s'),'user'=>$owner,'note'=>$note?:null]);}$pdo->commit();$savedId=$id;
            }else{$duplicate=$pdo->prepare('SELECT id FROM mt_requisition_materials WHERE created_by=:owner AND item_name=:name AND unit=:unit AND description_key=:description_key LIMIT 1');$duplicate->execute(['owner'=>$owner,'name'=>$name,'unit'=>$unit,'description_key'=>materialDescriptionKey($description)]);if($duplicate->fetchColumn())jsonResponse(['success'=>false,'message'=>'This material already has a saved rate for the selected unit. Open that entry to update its price.'],409);$pdo->beginTransaction();$insert=$pdo->prepare('INSERT INTO mt_requisition_materials(item_name,description,description_key,unit,current_price,created_by) VALUES(:name,:description,:description_key,:unit,:price,:owner)');$insert->execute(['name'=>$name,'description'=>$description?:null,'description_key'=>materialDescriptionKey($description),'unit'=>$unit,'price'=>$price,'owner'=>$owner]);$savedId=(int)$pdo->lastInsertId();$history=$pdo->prepare("INSERT INTO mt_requisition_material_price_history(material_id,old_price,new_price,unit,effective_at,source,changed_by,note) VALUES(:id,NULL,:new,:unit,:effective,'initial',:user,:note)");$history->execute(['id'=>$savedId,'new'=>$price,'unit'=>$unit,'effective'=>$effectiveAt->format('Y-m-d H:i:s'),'user'=>$owner,'note'=>$note?:null]);$pdo->commit();}
            jsonResponse(['success'=>true,'id'=>$savedId,'message'=>'Material details saved.']);
        }

        if ($action === 'get_material_detail') {
            $stmt=$pdo->prepare('SELECT mat.id,mat.item_name,mat.description,mat.unit,mat.current_price,mat.is_active,mat.created_at,mat.updated_at,'.recordEditFlagSql('mat','materials_details').','.recordDeleteFlagSql('mat').' FROM mt_requisition_materials mat WHERE mat.id=:id AND '.recordOwnerWhere('mat').' LIMIT 1');$stmt->execute(['id'=>(int)($_GET['id']??0)]);$material=$stmt->fetch();if(!$material)jsonResponse(['success'=>false,'message'=>'Material not found or unavailable.'],404);jsonResponse(['success'=>true,'material'=>$material]);
        }

        if ($action === 'get_material_price_history') {
            $id=(int)($_GET['id']??0);$check=$pdo->prepare('SELECT 1 FROM mt_requisition_materials mat WHERE mat.id=:id AND '.recordOwnerWhere('mat').' LIMIT 1');$check->execute(['id'=>$id]);if(!$check->fetchColumn())jsonResponse(['success'=>false,'message'=>'Material not found or unavailable.'],404);
            $stmt=$pdo->prepare("SELECT h.id,h.old_price,h.new_price,h.unit,h.effective_at,h.source,h.requisition_id,r.requisition_number,h.note,u.username FROM mt_requisition_material_price_history h LEFT JOIN mt_users u ON u.id=h.changed_by LEFT JOIN mt_requisitions r ON r.id=h.requisition_id WHERE h.material_id=:id ORDER BY h.effective_at DESC,h.id DESC");$stmt->execute(['id'=>$id]);jsonResponse(['success'=>true,'history'=>$stmt->fetchAll()]);
        }

        if ($action === 'delete_material_detail' && $_SERVER['REQUEST_METHOD']==='POST') {
            $stmt=$pdo->prepare('UPDATE mt_requisition_materials mat SET mat.is_active=0 WHERE mat.id=:id AND '.recordOwnerOnlyWhere('mat'));$stmt->execute(['id'=>(int)($_POST['id']??0)]);jsonResponse(['success'=>true,'message'=>'Material archived. Price history has been kept.']);
        }

        if ($action === 'search_departments') {
            $term = trim((string)($_GET['q'] ?? ''));
            if ($term === '') jsonResponse(['success' => true, 'departments' => []]);
            $stmt = $pdo->prepare('SELECT id, department_name FROM departments WHERE ' . recordOwnerWhere('departments') . ' AND LOWER(department_name) LIKE LOWER(:term) ORDER BY department_name LIMIT 10');
            $stmt->execute(['term' => '%' . $term . '%']);
            jsonResponse(['success' => true, 'departments' => $stmt->fetchAll()]);
        }

        if ($action === 'list_task_order_departments') {
            $stmt = $pdo->prepare('SELECT id, department_name FROM departments WHERE ' . recordOwnerWhere('departments') . ' ORDER BY department_name');
            $stmt->execute();
            jsonResponse(['success' => true, 'departments' => $stmt->fetchAll()]);
        }

        if ($action === 'save_department' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!appCan($pdo, 'employees', 'add')) jsonResponse(['success' => false, 'message' => 'You do not have permission to add departments.'], 403);
            $name = trim((string)($_POST['department_name'] ?? ''));
            if ($name === '') jsonResponse(['success' => false, 'message' => 'Department name is required.'], 422);
            $stmt = $pdo->prepare('SELECT id FROM departments WHERE ' . recordOwnerWhere('departments') . ' AND department_name=:name LIMIT 1');
            $stmt->execute(['name' => $name]);
            if ($stmt->fetchColumn()) jsonResponse(['success' => false, 'message' => 'This department is already saved. Search for it and select it.'], 409);
            $stmt = $pdo->prepare('INSERT INTO departments (department_name, key_activities, description, created_by) VALUES (:name,:activities,:description,:created_by)');
            $stmt->execute([
                'name' => $name,
                'activities' => trim((string)($_POST['key_activities'] ?? '')) ?: null,
                'description' => trim((string)($_POST['description'] ?? '')) ?: null,
                'created_by' => currentOwnerId(),
            ]);
            jsonResponse(['success' => true, 'department' => ['id' => (int)$pdo->lastInsertId(), 'department_name' => $name], 'message' => 'Department saved and selected.']);
        }

        if ($action === 'list_departments_manage') {
            $stmt = $pdo->query('SELECT d.id,d.department_name,d.key_activities,d.description,' . recordEditFlagSql('d','employees') . '
                FROM departments d WHERE ' . recordOwnerWhere('d') . ' ORDER BY d.department_name');
            jsonResponse(['success' => true, 'departments' => $stmt->fetchAll()]);
        }

        if ($action === 'update_department' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!appCan($pdo, 'employees', 'edit')) jsonResponse(['success' => false, 'message' => 'You do not have permission to edit departments.'], 403);
            $id = (int)($_POST['id'] ?? 0);
            $name = trim((string)($_POST['department_name'] ?? ''));
            $activities = trim((string)($_POST['key_activities'] ?? ''));
            $description = trim((string)($_POST['description'] ?? ''));
            if ($id < 1 || $name === '') jsonResponse(['success' => false, 'message' => 'Enter a department name.'], 422);
            if (mb_strlen($name) > 150 || mb_strlen($activities) > 4000 || mb_strlen($description) > 4000) jsonResponse(['success' => false, 'message' => 'Department information is too long.'], 422);
            $find = $pdo->prepare('SELECT d.id FROM departments d WHERE d.id=:id AND ' . recordOwnerWhere('d') . ' AND ' . recordEditWhere('d') . ' LIMIT 1');
            $find->execute(['id' => $id]);
            if (!$find->fetchColumn()) jsonResponse(['success' => false, 'message' => 'Department not found or you do not have permission to edit it.'], 404);
            $duplicate = $pdo->prepare('SELECT id FROM departments WHERE id<>:id AND ' . recordOwnerWhere('departments') . ' AND department_name=:name LIMIT 1');
            $duplicate->execute(['id' => $id, 'name' => $name]);
            if ($duplicate->fetchColumn()) jsonResponse(['success' => false, 'message' => 'A department with this name already exists.'], 409);
            $update = $pdo->prepare('UPDATE departments SET department_name=:name,key_activities=:activities,description=:description WHERE id=:id');
            $update->execute(['name' => $name, 'activities' => $activities ?: null, 'description' => $description ?: null, 'id' => $id]);
            jsonResponse(['success' => true, 'message' => 'Department updated successfully.']);
        }

        if ($action === 'list_employees') {
            $term = trim((string)($_GET['q'] ?? ''));
            $runningTaskCount="(SELECT COUNT(*) FROM mt_employee_assignments wa WHERE wa.employee_id=e.id AND wa.status IN ('Pending','In Progress','On Hold') AND ".recordOwnerWhere('wa').") AS running_task_count";
            $stmt = $pdo->prepare('SELECT e.id, e.employee_name, e.designation, e.address, e.mobile, e.department_id, d.department_name, d.key_activities, d.description AS department_description, ' . $runningTaskCount . ', ' . recordEditFlagSql('e','employees') . ', ' . recordDeleteFlagSql('e') . '
                FROM employees e INNER JOIN departments d ON d.id=e.department_id
                WHERE ' . recordOwnerWhere('e') . ' AND (e.employee_name LIKE :name_term OR e.address LIKE :address_term OR e.mobile LIKE :mobile_term OR d.department_name LIKE :department_term)
                ORDER BY e.employee_name');
            $likeTerm = '%' . $term . '%';
            $stmt->execute(['name_term' => $likeTerm, 'address_term' => $likeTerm, 'mobile_term' => $likeTerm, 'department_term' => $likeTerm]);
            jsonResponse(['success' => true, 'employees' => $stmt->fetchAll()]);
        }

        if ($action === 'get_employee') {
            $stmt = $pdo->prepare('SELECT e.id, e.employee_name, e.designation, e.address, e.mobile, e.department_id, d.department_name, d.key_activities, d.description AS department_description, ' . recordEditFlagSql('e','employees') . ', ' . recordDeleteFlagSql('e') . '
                FROM employees e INNER JOIN departments d ON d.id=e.department_id WHERE e.id=:id AND ' . recordOwnerWhere('e') . ' LIMIT 1');
            $stmt->execute(['id' => (int)($_GET['id'] ?? 0)]);
            $employee = $stmt->fetch();
            if (!$employee) jsonResponse(['success' => false, 'message' => 'Employee not found.'], 404);
            jsonResponse(['success' => true, 'employee' => $employee]);
        }

        if ($action === 'save_employee' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            $name = trim((string)($_POST['employee_name'] ?? ''));
            $designation = trim((string)($_POST['designation'] ?? ''));
            if(mb_strlen($designation)>120)jsonResponse(['success'=>false,'message'=>'Designation must be 120 characters or fewer.'],422);
            $departmentId = (int)($_POST['department_id'] ?? 0);
            if ($name === '') jsonResponse(['success' => false, 'message' => 'Employee name is required.'], 422);
            if ($departmentId < 1) jsonResponse(['success' => false, 'message' => 'Search for a saved department or add a new department.'], 422);
            $stmt = $pdo->prepare('SELECT id FROM departments WHERE id=:id AND ' . recordOwnerWhere('departments'));
            $stmt->execute(['id' => $departmentId]);
            if (!$stmt->fetchColumn()) jsonResponse(['success' => false, 'message' => 'Selected department was not found. Please select it again.'], 422);
            $values = [
                'employee_name' => $name,
                'designation' => $designation!==''?$designation:null,
                'address' => trim((string)($_POST['address'] ?? '')) ?: null,
                'mobile' => trim((string)($_POST['mobile'] ?? '')) ?: null,
                'department_id' => $departmentId,
            ];
            $id = (int)($_POST['id'] ?? 0);
            if ($id > 0) {
                if (!canEditAppRecord($pdo, 'employees', $id)) jsonResponse(['success'=>false,'message'=>'You do not have edit access to this employee.'],403);
                $values['id'] = $id;
                $stmt = $pdo->prepare('UPDATE employees SET employee_name=:employee_name, designation=:designation, address=:address, mobile=:mobile, department_id=:department_id WHERE id=:id AND ' . recordEditWhere('employees'));
                $stmt->execute($values);
            } else {
                $stmt = $pdo->prepare('INSERT INTO employees (employee_name,designation,address,mobile,department_id,created_by) VALUES (:employee_name,:designation,:address,:mobile,:department_id,:created_by)');
                $values['created_by'] = currentOwnerId();
                $stmt->execute($values);
            }
            jsonResponse(['success' => true, 'id'=>$id>0?$id:(int)$pdo->lastInsertId(), 'message' => 'Employee saved successfully.']);
        }

        if ($action === 'delete_employee' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            $employeeId=(int)($_POST['id']??0);$history=$pdo->prepare('SELECT COUNT(*) FROM mt_employee_assignments wa WHERE wa.employee_id=:id AND '.recordOwnerWhere('wa'));$history->execute(['id'=>$employeeId]);
            if((int)$history->fetchColumn()>0)jsonResponse(['success'=>false,'message'=>'This employee has assignment history and cannot be deleted. Keep the employee record to preserve the work history.'],409);
            $stmt = $pdo->prepare('DELETE FROM employees WHERE id=:id AND ' . recordOwnerOnlyWhere('employees'));
            $stmt->execute(['id' => $employeeId]);
            jsonResponse(['success' => true, 'message' => 'Employee deleted.']);
        }

        if ($action === 'list_employee_departments') {
            $sql = 'SELECT d.id,d.department_name,
                (SELECT COUNT(*) FROM employees e WHERE e.department_id=d.id AND ' . recordOwnerWhere('e') . ') AS employee_count,
                (SELECT COUNT(*) FROM mt_task_orders task_order WHERE FIND_IN_SET(d.id,task_order.department_ids)>0 AND task_order.production_status IN ("Open","In Progress","On Hold")
                    AND COALESCE((SELECT SUM(poi.quantity) FROM mt_task_order_items poi WHERE poi.task_order_id=task_order.id),0)>COALESCE((SELECT SUM(bi.quantity) FROM mt_bill_items bi INNER JOIN mt_task_order_items poi ON poi.id=bi.task_order_item_id WHERE poi.task_order_id=task_order.id),0)
                    AND COALESCE((SELECT SUM(poi.quantity) FROM mt_task_order_items poi WHERE poi.task_order_id=task_order.id),0)>COALESCE((SELECT SUM(CASE WHEN dc.received=1 THEN COALESCE(dci.received_quantity,0) ELSE 0 END) FROM mt_delivery_challan_items dci INNER JOIN mt_delivery_challans dc ON dc.id=dci.challan_id INNER JOIN mt_task_order_items poi ON poi.id=dci.task_order_item_id WHERE poi.task_order_id=task_order.id),0)
                    AND ' . recordOwnerWhere('task_order') . ') AS active_task_order_count
                FROM departments d WHERE ' . recordOwnerWhere('d') . ' ORDER BY d.department_name';
            $stmt=$pdo->query($sql);$departmentRows=$stmt->fetchAll();
            if(!appCan($pdo,'task_orders','view'))foreach($departmentRows as &$departmentRow)$departmentRow['active_task_order_count']=0;
            unset($departmentRow);
            jsonResponse(['success'=>true,'departments'=>$departmentRows]);
        }

        if ($action === 'get_task_order_assignment_options') {
            $taskOrderId=(int)($_GET['task_order_id']??0);
            $departmentId=(int)($_GET['department_id']??0);
            if(!appCan($pdo,'task_orders','view'))jsonResponse(['success'=>false,'message'=>'Task Order view permission is required to assign its items.'],403);
            $orderQuery=$pdo->prepare('SELECT task_order.id,task_order.to_number,task_order.project_name,task_order.department_ids,task_order.production_status FROM mt_task_orders task_order WHERE task_order.id=:id AND '.recordOwnerWhere('task_order').' LIMIT 1');
            $orderQuery->execute(['id'=>$taskOrderId]);$order=$orderQuery->fetch();
            if(!$order||!in_array($order['production_status'],['Open','In Progress','On Hold'],true))jsonResponse(['success'=>false,'message'=>'This Task Order is closed or unavailable.'],404);
            $itemQuery=$pdo->prepare('SELECT poi.id,poi.serial_no,poi.item_name,poi.item_description,poi.size_text,poi.quantity,poi.unit,
                COALESCE((SELECT SUM(bi.quantity) FROM mt_bill_items bi WHERE bi.task_order_item_id=poi.id),0) AS billed_quantity,
                COALESCE((SELECT SUM(CASE WHEN dc.received=1 THEN COALESCE(dci.received_quantity,0) ELSE 0 END) FROM mt_delivery_challan_items dci INNER JOIN mt_delivery_challans dc ON dc.id=dci.challan_id WHERE dci.task_order_item_id=poi.id),0) AS delivered_quantity
                FROM mt_task_order_items poi WHERE poi.task_order_id=:id ORDER BY poi.serial_no,poi.id');
            $itemQuery->execute(['id'=>$taskOrderId]);$items=$itemQuery->fetchAll();
            $departmentIds=array_values(array_filter(array_map('intval',explode(',',(string)$order['department_ids']))));
            if(!in_array($departmentId,$departmentIds,true))jsonResponse(['success'=>false,'message'=>'This department is not tagged on the selected Task Order.'],422);
            $targets=[];
            if($departmentId>0){$targetQuery=$pdo->prepare('SELECT d.id AS department_id,d.department_name,e.id AS employee_id,e.employee_name FROM departments d INNER JOIN employees e ON e.department_id=d.id WHERE d.id=:department AND '.recordOwnerWhere('d').' AND '.recordOwnerWhere('e').' ORDER BY e.employee_name');$targetQuery->execute(['department'=>$departmentId]);$targets=$targetQuery->fetchAll();}
            $assignmentQuery=$pdo->prepare('SELECT wa.task_order_item_id,wa.department_id,wa.employee_id,wa.status,e.employee_name,d.department_name FROM mt_employee_assignments wa INNER JOIN employees e ON e.id=wa.employee_id INNER JOIN departments d ON d.id=wa.department_id WHERE wa.task_order_id=:id AND wa.status<>"Cancelled" AND '.recordOwnerWhere('wa').' AND '.recordOwnerWhere('e').' ORDER BY d.department_name,e.employee_name');$assignmentQuery->execute(['id'=>$taskOrderId]);
            jsonResponse(['success'=>true,'order'=>$order,'items'=>$items,'targets'=>$targets,'assignments'=>$assignmentQuery->fetchAll()]);
        }

        if ($action === 'get_department_work') {
            $departmentId=(int)($_GET['department_id']??0);
            $dept=$pdo->prepare('SELECT id,department_name FROM departments d WHERE d.id=:id AND '.recordOwnerWhere('d').' LIMIT 1');
            $dept->execute(['id'=>$departmentId]);$department=$dept->fetch();
            if(!$department)jsonResponse(['success'=>false,'message'=>'Department not found.'],404);
            $taskOrders=[];if(appCan($pdo,'task_orders','view')){$orders=$pdo->prepare('SELECT task_order.id,task_order.to_number,task_order.project_name,task_order.production_status,task_order.delivery_at,task_order.order_type,task_order.created_at,co.company_name,c.customer_name,(SELECT COUNT(*) FROM mt_task_order_items item_count WHERE item_count.task_order_id=task_order.id) AS item_count
                FROM mt_task_orders task_order INNER JOIN customers c ON c.id=task_order.client_id LEFT JOIN companies co ON co.id=c.company_id
                WHERE FIND_IN_SET(:department_id,task_order.department_ids)>0 AND task_order.production_status IN ("Open","In Progress","On Hold")
                    AND COALESCE((SELECT SUM(poi.quantity) FROM mt_task_order_items poi WHERE poi.task_order_id=task_order.id),0)>COALESCE((SELECT SUM(bi.quantity) FROM mt_bill_items bi INNER JOIN mt_task_order_items poi ON poi.id=bi.task_order_item_id WHERE poi.task_order_id=task_order.id),0)
                    AND COALESCE((SELECT SUM(poi.quantity) FROM mt_task_order_items poi WHERE poi.task_order_id=task_order.id),0)>COALESCE((SELECT SUM(CASE WHEN dc.received=1 THEN COALESCE(dci.received_quantity,0) ELSE 0 END) FROM mt_delivery_challan_items dci INNER JOIN mt_delivery_challans dc ON dc.id=dci.challan_id INNER JOIN mt_task_order_items poi ON poi.id=dci.task_order_item_id WHERE poi.task_order_id=task_order.id),0)
                    AND '.recordOwnerWhere('task_order').' ORDER BY task_order.delivery_at,task_order.id DESC');$orders->execute(['department_id'=>$departmentId]);$taskOrders=$orders->fetchAll();}
            $employees=$pdo->prepare('SELECT e.id,e.employee_name,e.mobile FROM employees e WHERE e.department_id=:department_id AND '.recordOwnerWhere('e').' ORDER BY e.employee_name');
            $employees->execute(['department_id'=>$departmentId]);
            $assignments=$pdo->prepare('SELECT wa.id,wa.task_order_id,wa.title,wa.details,wa.status,wa.due_at,wa.created_at,e.id AS employee_id,e.employee_name,t.to_number,t.project_name
                FROM mt_employee_assignments wa INNER JOIN employees e ON e.id=wa.employee_id LEFT JOIN mt_task_orders t ON t.id=wa.task_order_id
                WHERE wa.department_id=:department_id AND wa.status IN ("Pending","In Progress","On Hold") AND '.recordOwnerWhere('wa').' AND '.recordOwnerWhere('e').' ORDER BY wa.due_at,wa.id DESC');
            $assignments->execute(['department_id'=>$departmentId]);
            jsonResponse(['success'=>true,'department'=>$department,'task_orders'=>$taskOrders,'employees'=>$employees->fetchAll(),'assignments'=>$assignments->fetchAll()]);
        }

        if ($action === 'list_employee_assignments') {
            $employeeId=(int)($_GET['employee_id']??0);$params=[];$where=recordOwnerWhere('wa').' AND '.recordOwnerWhere('e');
            if($employeeId>0){$where.=' AND wa.employee_id=:employee_id';$params['employee_id']=$employeeId;}
            $taskOrderFields=appCan($pdo,'task_orders','view')?'t.to_number,t.project_name':'NULL AS to_number,NULL AS project_name';
            $stmt=$pdo->prepare('SELECT wa.id,wa.employee_id,wa.department_id,wa.task_order_id,wa.task_order_item_id,wa.title,wa.details,wa.status,wa.due_at,wa.created_at,wa.completed_at,e.employee_name,d.department_name,'.$taskOrderFields.' FROM mt_employee_assignments wa INNER JOIN employees e ON e.id=wa.employee_id INNER JOIN departments d ON d.id=wa.department_id LEFT JOIN mt_task_orders t ON t.id=wa.task_order_id WHERE '.$where.' AND wa.status IN ("Pending","In Progress","On Hold") ORDER BY FIELD(wa.status,"Pending","In Progress","On Hold"),wa.due_at,wa.id DESC');
            $stmt->execute($params);jsonResponse(['success'=>true,'assignments'=>$stmt->fetchAll()]);
        }

        if ($action === 'get_employee_assignment_history') {
            $id=(int)($_GET['id']??0);$employeeId=(int)($_GET['employee_id']??0);$employeeFilter=$employeeId>0?' AND wa.employee_id=:employee_id':'';$assignmentQuery=$pdo->prepare('SELECT wa.id,wa.title,wa.status,wa.due_at,wa.task_order_id,wa.task_order_item_id,e.employee_name,d.department_name,t.to_number,t.project_name FROM mt_employee_assignments wa INNER JOIN employees e ON e.id=wa.employee_id INNER JOIN departments d ON d.id=wa.department_id LEFT JOIN mt_task_orders t ON t.id=wa.task_order_id WHERE wa.id=:id'.$employeeFilter.' AND '.recordOwnerWhere('wa').' AND '.recordOwnerWhere('e').' LIMIT 1');$params=['id'=>$id];if($employeeId>0)$params['employee_id']=$employeeId;$assignmentQuery->execute($params);$assignment=$assignmentQuery->fetch();if(!$assignment)jsonResponse(['success'=>false,'message'=>'Assignment not found.'],404);
            $historyQuery=$pdo->prepare('SELECT id,progress_note,status,updated_by,created_at FROM mt_employee_assignment_updates WHERE assignment_id=:id ORDER BY created_at DESC,id DESC');$historyQuery->execute(['id'=>$id]);$editQuery=$pdo->prepare('SELECT 1 FROM mt_employee_assignments wa WHERE wa.id=:id AND '.recordEditWhere('wa').' LIMIT 1');$editQuery->execute(['id'=>$id]);jsonResponse(['success'=>true,'assignment'=>$assignment,'history'=>$historyQuery->fetchAll(),'can_edit'=>(bool)$editQuery->fetchColumn()]);
        }

        if ($action === 'save_employee_assignment_progress' && $_SERVER['REQUEST_METHOD']==='POST') {
            $id=(int)($_POST['id']??0);$note=trim((string)($_POST['progress_note']??''));$status=(string)($_POST['status']??'');if(mb_strlen($note)>4000)jsonResponse(['success'=>false,'message'=>'Progress update must be 4,000 characters or fewer.'],422);if(!in_array($status,['Pending','In Progress','On Hold','Completed'],true))jsonResponse(['success'=>false,'message'=>'Choose a valid assignment status.'],422);
            $assignmentQuery=$pdo->prepare('SELECT wa.id FROM mt_employee_assignments wa WHERE wa.id=:id AND '.recordEditWhere('wa').' LIMIT 1');$assignmentQuery->execute(['id'=>$id]);if(!$assignmentQuery->fetchColumn())jsonResponse(['success'=>false,'message'=>'Assignment not found or you cannot edit it.'],404);
            $pdo->beginTransaction();try{$pdo->prepare('INSERT INTO mt_employee_assignment_updates(assignment_id,progress_note,status,updated_by) VALUES(:id,:note,:status,:user)')->execute(['id'=>$id,'note'=>$note,'status'=>$status,'user'=>currentOwnerId()]);$pdo->prepare('UPDATE mt_employee_assignments wa SET status=:status,completed_at=IF(:completed=1,COALESCE(completed_at,NOW()),NULL) WHERE wa.id=:id AND '.recordEditWhere('wa'))->execute(['status'=>$status,'completed'=>$status==='Completed'?1:0,'id'=>$id]);$pdo->commit();}catch(Throwable $error){if($pdo->inTransaction())$pdo->rollBack();throw $error;}
            jsonResponse(['success'=>true,'message'=>'Progress update saved.']);
        }

        if ($action === 'bulk_update_item_assignments' && $_SERVER['REQUEST_METHOD']==='POST') {
            $id=(int)($_POST['id']??0);$status=(string)($_POST['status']??'');$statusLabels=['Completed'=>'Fully Completed','Cancelled'=>'Fully Cancelled','On Hold'=>'Fully Hold'];if(!isset($statusLabels[$status]))jsonResponse(['success'=>false,'message'=>'Choose Fully Completed, Fully Cancelled, or Fully Hold.'],422);
            $sourceQuery=$pdo->prepare('SELECT wa.id,wa.task_order_id,wa.task_order_item_id,wa.title FROM mt_employee_assignments wa WHERE wa.id=:id AND wa.task_order_item_id IS NOT NULL AND '.recordEditWhere('wa').' LIMIT 1');$sourceQuery->execute(['id'=>$id]);$source=$sourceQuery->fetch();if(!$source)jsonResponse(['success'=>false,'message'=>'Task Order item assignment not found or unavailable.'],404);
            $assignmentQuery=$pdo->prepare('SELECT wa.id FROM mt_employee_assignments wa WHERE wa.task_order_item_id=:item AND wa.task_order_id=:task_order AND '.recordEditWhere('wa').' ORDER BY wa.id FOR UPDATE');
            $pdo->beginTransaction();try{$assignmentQuery->execute(['item'=>$source['task_order_item_id'],'task_order'=>$source['task_order_id']]);$ids=array_map('intval',$assignmentQuery->fetchAll(PDO::FETCH_COLUMN));$note='Bulk status applied: '.$statusLabels[$status].' to all assignments for this Task Order item.';$history=$pdo->prepare('INSERT INTO mt_employee_assignment_updates(assignment_id,progress_note,status,updated_by) VALUES(:id,:note,:status,:user)');$update=$pdo->prepare('UPDATE mt_employee_assignments wa SET status=:status,completed_at=IF(:completed=1,COALESCE(completed_at,NOW()),NULL) WHERE wa.id=:id AND '.recordEditWhere('wa'));foreach($ids as $assignmentId){$history->execute(['id'=>$assignmentId,'note'=>$note,'status'=>$status,'user'=>currentOwnerId()]);$update->execute(['status'=>$status,'completed'=>$status==='Completed'?1:0,'id'=>$assignmentId]);}$pdo->commit();}catch(Throwable $error){if($pdo->inTransaction())$pdo->rollBack();throw $error;}
            jsonResponse(['success'=>true,'updated_count'=>count($ids),'message'=>$statusLabels[$status].' applied to '.$source['title'].' for '.count($ids).' assignments.']);
        }

        if ($action === 'list_task_order_assignments') {
            $taskOrderId=(int)($_GET['task_order_id']??0);$stmt=$pdo->prepare('SELECT wa.id,wa.title,wa.details,wa.status,wa.due_at,wa.task_order_item_id,e.employee_name,d.id AS department_id,d.department_name,poi.serial_no,poi.item_name,poi.size_text FROM mt_employee_assignments wa INNER JOIN mt_task_orders task_order ON task_order.id=wa.task_order_id INNER JOIN employees e ON e.id=wa.employee_id INNER JOIN departments d ON d.id=wa.department_id LEFT JOIN mt_task_order_items poi ON poi.id=wa.task_order_item_id WHERE wa.task_order_id=:id AND '.recordOwnerWhere('task_order').' AND '.recordOwnerWhere('wa').' AND '.recordOwnerWhere('e').' ORDER BY d.department_name,poi.serial_no,e.employee_name,wa.id');$stmt->execute(['id'=>$taskOrderId]);jsonResponse(['success'=>true,'assignments'=>$stmt->fetchAll()]);
        }

        if ($action === 'save_employee_assignment' && $_SERVER['REQUEST_METHOD']==='POST') {
            $departmentId=(int)($_POST['department_id']??0);$taskOrderId=(int)($_POST['task_order_id']??0);$title=trim((string)($_POST['title']??''));$details=trim((string)($_POST['details']??''));$dueInput=trim((string)($_POST['due_at']??''));
            $targets=json_decode((string)($_POST['targets_json']??'[]'),true);$itemIds=json_decode((string)($_POST['item_ids_json']??'[]'),true);
            if(!is_array($targets)||!$targets||count($targets)>100||!is_array($itemIds)||count($itemIds)>200)jsonResponse(['success'=>false,'message'=>'Choose at least one employee and valid work item.'],422);
            if($details!==''&&mb_strlen($details)>4000)jsonResponse(['success'=>false,'message'=>'Details must be 4,000 characters or fewer.'],422);
            $dueAt=null;if($dueInput!==''){$dueAt=str_replace('T',' ',$dueInput);if(preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/',$dueAt))$dueAt.=':00';$date=DateTime::createFromFormat('Y-m-d H:i:s',$dueAt);if(!$date||$date->format('Y-m-d H:i:s')!==$dueAt)jsonResponse(['success'=>false,'message'=>'Enter a valid due date and time.'],422);}
            $uniqueTargets=[];foreach($targets as $target){$dep=(int)($target['department_id']??0);$emp=(int)($target['employee_id']??0);if($dep<1||$emp<1)jsonResponse(['success'=>false,'message'=>'Choose valid department and employee pairs.'],422);$uniqueTargets[$dep.':'.$emp]=['department_id'=>$dep,'employee_id'=>$emp];}$targets=array_values($uniqueTargets);
            $order=null;$items=[];
            if($taskOrderId>0){
                if(!appCan($pdo,'task_orders','view'))jsonResponse(['success'=>false,'message'=>'Task Order view permission is required to assign its items.'],403);
                if(!$itemIds)jsonResponse(['success'=>false,'message'=>'Select at least one Task Order item.'],422);
                $orderQuery=$pdo->prepare('SELECT task_order.id,task_order.to_number,task_order.project_name,task_order.department_ids,task_order.production_status FROM mt_task_orders task_order WHERE task_order.id=:id AND '.recordOwnerWhere('task_order').' LIMIT 1');$orderQuery->execute(['id'=>$taskOrderId]);$order=$orderQuery->fetch();
                if(!$order||!in_array($order['production_status'],['Open','In Progress','On Hold'],true))jsonResponse(['success'=>false,'message'=>'This Task Order is closed or unavailable.'],422);
                $departmentIds=array_values(array_filter(array_map('intval',explode(',',(string)$order['department_ids']))));
                if(!in_array($departmentId,$departmentIds,true))jsonResponse(['success'=>false,'message'=>'Choose a department tagged on this Task Order.'],422);foreach($targets as $target)if($target['department_id']!==$departmentId)jsonResponse(['success'=>false,'message'=>'Assign from one department at a time. Choose an employee from the selected department.'],422);
                $targetDepartments=array_column($targets,'department_id');if(count($targetDepartments)!==count(array_unique($targetDepartments)))jsonResponse(['success'=>false,'message'=>'Choose only one employee per department for each Task Order item.'],422);
                $itemIds=array_values(array_unique(array_filter(array_map('intval',$itemIds),static fn(int $id):bool=>$id>0)));$marks=implode(',',array_fill(0,count($itemIds),'?'));
                $itemQuery=$pdo->prepare('SELECT poi.id,poi.serial_no,poi.item_name,poi.item_description,poi.size_text,poi.quantity FROM mt_task_order_items poi WHERE poi.task_order_id=? AND poi.id IN ('.$marks.') AND poi.quantity>COALESCE((SELECT SUM(bi.quantity) FROM mt_bill_items bi WHERE bi.task_order_item_id=poi.id),0) AND poi.quantity>COALESCE((SELECT SUM(CASE WHEN dc.received=1 THEN COALESCE(dci.received_quantity,0) ELSE 0 END) FROM mt_delivery_challan_items dci INNER JOIN mt_delivery_challans dc ON dc.id=dci.challan_id WHERE dci.task_order_item_id=poi.id),0) ORDER BY poi.serial_no,poi.id');$itemQuery->execute(array_merge([$taskOrderId],$itemIds));$items=$itemQuery->fetchAll();if(count($items)!==count($itemIds))jsonResponse(['success'=>false,'message'=>'One or more selected items are fully billed, delivered, or unavailable. Refresh the Task Order and try again.'],422);
            }else{
                if($title===''||mb_strlen($title)>190)jsonResponse(['success'=>false,'message'=>'Enter an assignment title up to 190 characters.'],422);
                if($itemIds)jsonResponse(['success'=>false,'message'=>'Task Order items require a Task Order.'],422);
                foreach($targets as $target)if($target['department_id']!==$departmentId)jsonResponse(['success'=>false,'message'=>'Other work can only be assigned within the selected department.'],422);
                $items=[['id'=>null,'item_name'=>$title,'serial_no'=>null]];
            }
            $employeeQuery=$pdo->prepare('SELECT e.id,e.department_id,e.created_by FROM employees e WHERE e.id=:employee AND e.department_id=:department AND '.recordOwnerWhere('e').' LIMIT 1');
            foreach($targets as $target){$employeeQuery->execute(['employee'=>$target['employee_id'],'department'=>$target['department_id']]);if(!$employeeQuery->fetch())jsonResponse(['success'=>false,'message'=>'Choose employees from the selected departments.'],422);}
            $insert=$pdo->prepare('INSERT INTO mt_employee_assignments(department_id,employee_id,task_order_id,task_order_item_id,title,details,due_at,assigned_by,created_by) VALUES(:department,:employee,:task_order,:item,:title,:details,:due,:assigned_by,:owner)');
            $conflictMessage=null;$pdo->beginTransaction();try{
                if($taskOrderId>0){$itemMarks=implode(',',array_fill(0,count($itemIds),'?'));$departmentTargetIds=array_values(array_unique(array_column($targets,'department_id')));$departmentMarks=implode(',',array_fill(0,count($departmentTargetIds),'?'));$pdo->prepare('SELECT id FROM mt_task_order_items WHERE task_order_id=? AND id IN ('.$itemMarks.') FOR UPDATE')->execute(array_merge([$taskOrderId],$itemIds));$existingQuery=$pdo->prepare('SELECT wa.task_order_item_id,wa.department_id,e.employee_name,d.department_name FROM mt_employee_assignments wa INNER JOIN employees e ON e.id=wa.employee_id INNER JOIN departments d ON d.id=wa.department_id WHERE wa.task_order_id=? AND wa.task_order_item_id IN ('.$itemMarks.') AND wa.department_id IN ('.$departmentMarks.') AND wa.status IN ("Pending","In Progress","On Hold","Completed") FOR UPDATE');$existingQuery->execute(array_merge([$taskOrderId],$itemIds,$departmentTargetIds));$existingAssignments=$existingQuery->fetchAll();foreach($items as $item){foreach($targets as $target){foreach($existingAssignments as $existing){if((int)$existing['task_order_item_id']===(int)$item['id']&&(int)$existing['department_id']===(int)$target['department_id']){$conflictMessage=$existing['department_name'].': this item is already assigned to '.$existing['employee_name'].'. Cancel the old assignment before assigning it again.';break 3;}}}}}
                if($conflictMessage===null){foreach($items as $item){$itemTitle=$taskOrderId>0?trim(($item['serial_no']?($item['serial_no'].'. '):'').$item['item_name'].($item['size_text']?' - '.$item['size_text']:'')):$title;if(mb_strlen($itemTitle)>190)$itemTitle=mb_substr($itemTitle,0,190);$assignmentDetails=trim(implode("\n",array_filter([$taskOrderId>0?trim((string)$item['item_description']):'', $details])));foreach($targets as $target){$employeeQuery->execute(['employee'=>$target['employee_id'],'department'=>$target['department_id']]);$employeeRow=$employeeQuery->fetch();$insert->execute(['department'=>$target['department_id'],'employee'=>$target['employee_id'],'task_order'=>$taskOrderId?:null,'item'=>$item['id'],'title'=>$itemTitle,'details'=>$assignmentDetails?:null,'due'=>$dueAt,'assigned_by'=>currentOwnerId(),'owner'=>(int)($employeeRow['created_by']?:currentOwnerId())]);}}if($order&&$order['production_status']==='Open')$pdo->prepare("UPDATE mt_task_orders SET production_status='In Progress' WHERE id=:id")->execute(['id'=>$taskOrderId]);}
                $pdo->commit();
            }catch(Throwable $error){if($pdo->inTransaction())$pdo->rollBack();throw $error;}
            if($conflictMessage!==null)jsonResponse(['success'=>false,'message'=>$conflictMessage],409);
            jsonResponse(['success'=>true,'message'=>'Selected item(s) assigned successfully.']);
        }

        if ($action === 'update_employee_assignment' && $_SERVER['REQUEST_METHOD']==='POST') {
            $id=(int)($_POST['id']??0);$status=(string)($_POST['status']??'');if(!in_array($status,['Pending','In Progress','On Hold','Completed'],true))jsonResponse(['success'=>false,'message'=>'Choose a valid assignment status.'],422);
            $stmt=$pdo->prepare('SELECT id FROM mt_employee_assignments wa WHERE wa.id=:id AND '.recordEditWhere('wa').' LIMIT 1');$stmt->execute(['id'=>$id]);if(!$stmt->fetchColumn())jsonResponse(['success'=>false,'message'=>'Assignment not found or you cannot edit it.'],404);
            $pdo->prepare('UPDATE mt_employee_assignments wa SET status=:status,completed_at=IF(:completed=1,COALESCE(completed_at,NOW()),NULL) WHERE wa.id=:id AND '.recordEditWhere('wa'))->execute(['status'=>$status,'completed'=>$status==='Completed'?1:0,'id'=>$id]);
            jsonResponse(['success'=>true,'message'=>'Assignment status updated.']);
        }

        if ($action === 'list_task_order_clients') {
            $stmt = $pdo->query('SELECT c.id, c.customer_name, co.company_name, co.address AS company_address FROM customers c
                INNER JOIN companies co ON co.id=c.company_id WHERE ' . recordOwnerWhere('c') . ' ORDER BY co.company_name, c.customer_name');
            jsonResponse(['success' => true, 'clients' => $stmt->fetchAll()]);
        }

        if ($action === 'list_billable_task_orders') {
            $term = trim((string)($_GET['q'] ?? ''));
            $stmt = $pdo->prepare("SELECT task_order.id, task_order.to_number, task_order.project_name, task_order.created_at,
                    c.id AS client_id, c.company_id, c.customer_name, co.company_name,
                    COALESCE(availability.pending_item_count,0) AS pending_item_count,
                    COALESCE(availability.pending_quantity,0) AS pending_quantity
                FROM mt_task_orders task_order
                INNER JOIN customers c ON c.id=task_order.client_id
                LEFT JOIN companies co ON co.id=c.company_id
                LEFT JOIN (
                    SELECT poi.task_order_id,
                        SUM(CASE WHEN poi.quantity-COALESCE(billed.quantity,0)>0 THEN 1 ELSE 0 END) AS pending_item_count,
                        SUM(GREATEST(poi.quantity-COALESCE(billed.quantity,0),0)) AS pending_quantity
                    FROM mt_task_order_items poi
                    LEFT JOIN (SELECT task_order_item_id, SUM(quantity) AS quantity FROM mt_bill_items GROUP BY task_order_item_id) billed
                        ON billed.task_order_item_id=poi.id
                    GROUP BY poi.task_order_id
                ) availability ON availability.task_order_id=task_order.id
                WHERE " . recordOwnerWhere('task_order') . " AND COALESCE(availability.pending_item_count,0)>0
                    AND (task_order.to_number LIKE :to_term OR task_order.project_name LIKE :project_term OR c.customer_name LIKE :client_term OR COALESCE(co.company_name,'') LIKE :company_term)
                ORDER BY task_order.created_at DESC, task_order.id DESC");
            $like = '%' . $term . '%';
            $stmt->execute(['to_term' => $like, 'project_term' => $like, 'client_term' => $like, 'company_term' => $like]);
            jsonResponse(['success' => true, 'task_orders' => $stmt->fetchAll()]);
        }

        if ($action === 'get_billable_task_order_items') {
            $taskOrderIds = array_values(array_unique(array_filter(array_map('intval', explode(',', (string)($_GET['ids'] ?? ''))))));
            if (!$taskOrderIds) jsonResponse(['success' => true, 'items' => []]);
            $placeholders = implode(',', array_fill(0, count($taskOrderIds), '?'));
            $stmt = $pdo->prepare("SELECT task_order.id, c.company_id FROM mt_task_orders task_order INNER JOIN customers c ON c.id=task_order.client_id WHERE " . recordOwnerWhere('task_order') . " AND task_order.id IN ($placeholders)");
            $stmt->execute($taskOrderIds);
            $selectedOrders = $stmt->fetchAll();
            $companyIds = array_values(array_unique(array_map('intval', array_column($selectedOrders, 'company_id'))));
            if (count($selectedOrders) !== count($taskOrderIds) || count($companyIds) !== 1 || $companyIds[0] < 1) jsonResponse(['success' => false, 'message' => 'Select valid task orders for one company only.'], 422);
            $stmt = $pdo->prepare("SELECT poi.id, poi.task_order_id, task_order.to_number, task_order.project_name,
                    poi.serial_no, poi.item_name, poi.item_description, poi.size_text, poi.quantity AS ordered_quantity,
                    poi.unit, poi.total_units, poi.unit_rate, poi.line_total,
                    COALESCE(billed.quantity,0) AS billed_quantity,
                    GREATEST(poi.quantity-COALESCE(billed.quantity,0),0) AS remaining_quantity
                FROM mt_task_order_items poi
                INNER JOIN mt_task_orders task_order ON task_order.id=poi.task_order_id
                LEFT JOIN (SELECT task_order_item_id, SUM(quantity) AS quantity FROM mt_bill_items GROUP BY task_order_item_id) billed
                    ON billed.task_order_item_id=poi.id
                WHERE " . recordOwnerWhere('task_order') . " AND poi.task_order_id IN ($placeholders)
                ORDER BY task_order.id, poi.serial_no, poi.id");
            $stmt->execute($taskOrderIds);
            jsonResponse(['success' => true, 'items' => $stmt->fetchAll()]);
        }

        if ($action === 'list_deleted_money_receipts') {
            $term=trim((string)($_GET['q']??''));$params=[];$searchSql='';
            if($term!==''){$searchSql=" AND (r.receipt_number LIKE :receipt OR c.customer_name LIKE :client OR COALESCE(co.company_name,'') LIKE :company OR r.delete_reason LIKE :reason)";$like='%'.$term.'%';$params=['receipt'=>$like,'client'=>$like,'company'=>$like,'reason'=>$like];}
            $stmt=$pdo->prepare("SELECT r.id,r.receipt_number,r.amount_total,r.payment_date,r.payment_method,r.delete_reason,r.deleted_at,
                    c.customer_name,co.company_name,u.username AS deleted_by_name,
                    COALESCE(archive_totals.payment_count,0) AS payment_count
                FROM mt_money_receipts r INNER JOIN customers c ON c.id=r.client_id LEFT JOIN companies co ON co.id=r.company_id
                LEFT JOIN mt_users u ON u.id=r.deleted_by
                LEFT JOIN (SELECT receipt_id,COUNT(*) AS payment_count FROM mt_money_receipt_payment_archive GROUP BY receipt_id) archive_totals ON archive_totals.receipt_id=r.id
                WHERE r.deleted_at IS NOT NULL AND ".recordOwnerWhere('r').$searchSql." ORDER BY r.deleted_at DESC,r.id DESC LIMIT 500");
            $stmt->execute($params);jsonResponse(['success'=>true,'receipts'=>$stmt->fetchAll()]);
        }

        if ($action === 'list_payment_history') {
            $filters = [];
            $params = [];
            $companyId = (int)($_GET['company_id'] ?? 0);
            $dateFrom = trim((string)($_GET['date_from'] ?? ''));
            $dateTo = trim((string)($_GET['date_to'] ?? ''));
            $term = trim((string)($_GET['q'] ?? ''));
            if ($companyId > 0) { $filters[] = 'COALESCE(b.company_id,c.company_id)=:company_id'; $params['company_id'] = $companyId; }
            foreach (['date_from' => $dateFrom, 'date_to' => $dateTo] as $key => $dateValue) {
                if ($dateValue === '') continue;
                $parsed = DateTime::createFromFormat('Y-m-d', $dateValue);
                if (!$parsed || $parsed->format('Y-m-d') !== $dateValue) jsonResponse(['success' => false, 'message' => 'Enter valid payment history dates.'], 422);
                if ($key === 'date_from') { $filters[] = 'p.payment_date>=:date_from'; $params['date_from'] = $dateValue . ' 00:00:00'; }
                else { $filters[] = 'p.payment_date<=:date_to'; $params['date_to'] = $dateValue . ' 23:59:59'; }
            }
            if ($term !== '') {
                $filters[] = '(b.bill_number LIKE :bill_term OR COALESCE(co.company_name,\'\') LIKE :company_term OR task_order.project_name LIKE :project_term OR p.note LIKE :note_term OR r.receipt_number LIKE :receipt_term)';
                $like = '%' . $term . '%';
                $params += ['bill_term' => $like, 'company_term' => $like, 'project_term' => $like, 'note_term' => $like, 'receipt_term' => $like];
            }
            $filters[] = recordOwnerWhere('b');
            $where = 'WHERE ' . implode(' AND ', $filters);
            $stmt = $pdo->prepare("SELECT p.id,p.payment_amount,p.payment_date,p.note,p.payment_method,p.receipt_id,r.receipt_number,b.id AS bill_id,b.bill_number,b.total_amount,
                    COALESCE(b.company_id,c.company_id) AS company_id,co.company_name,
                    GROUP_CONCAT(DISTINCT task_order.project_name ORDER BY task_order.id SEPARATOR ', ') AS bill_name
                FROM mt_bill_payments p
                INNER JOIN mt_bills b ON b.id=p.bill_id
                LEFT JOIN mt_money_receipts r ON r.id=p.receipt_id
                LEFT JOIN customers c ON c.id=b.client_id
                LEFT JOIN companies co ON co.id=COALESCE(b.company_id,c.company_id)
                LEFT JOIN mt_bill_items bi ON bi.bill_id=b.id
                LEFT JOIN mt_task_orders task_order ON task_order.id=bi.task_order_id
                $where
                GROUP BY p.id,p.payment_amount,p.payment_date,p.note,p.payment_method,p.receipt_id,r.receipt_number,b.id,b.bill_number,b.total_amount,b.company_id,c.company_id,co.company_name
                ORDER BY p.payment_date DESC,p.id DESC");
            $stmt->execute($params);
            jsonResponse(['success' => true, 'payments' => $stmt->fetchAll()]);
        }

        if ($action === 'list_payment_clients') {
            $stmt = $pdo->query("SELECT c.id,c.customer_name,c.company_id,co.company_name
                FROM customers c LEFT JOIN companies co ON co.id=c.company_id
                WHERE " . recordOwnerWhere('c') . " ORDER BY co.company_name,c.customer_name");
            jsonResponse(['success' => true, 'clients' => $stmt->fetchAll()]);
        }

        if ($action === 'get_client_due_bills') {
            $clientId = (int)($_GET['client_id'] ?? 0);
            $clientQuery=$pdo->prepare('SELECT id,company_id FROM customers WHERE id=:id AND '.recordOwnerWhere('customers').' LIMIT 1');
            $clientQuery->execute(['id'=>$clientId]);$selectedClient=$clientQuery->fetch();
            if(!$selectedClient)jsonResponse(['success'=>false,'message'=>'Client not found.'],404);
            $companyId=(int)($selectedClient['company_id']??0);
            $clientScope=$companyId>0?'COALESCE(b.company_id,c.company_id)=:company_id':'b.client_id=:client_id';
            $clientParams=$companyId>0?['company_id'=>$companyId]:['client_id'=>$clientId];
            $stmt = $pdo->prepare("SELECT b.id,b.bill_number,b.created_at,b.total_amount,b.client_id,
                    c.customer_name,co.company_name,
                    GROUP_CONCAT(DISTINCT task_order.project_name ORDER BY task_order.id SEPARATOR ', ') AS bill_name,
                COALESCE(payments.total_received,0) AS received_amount,
                    COALESCE(discounts.total_discount,0) AS discount_amount,
                    GREATEST(b.total_amount-COALESCE(payments.total_received,0)-COALESCE(discounts.total_discount,0),0) AS balance_amount
                FROM mt_bills b
                LEFT JOIN customers c ON c.id=b.client_id
                LEFT JOIN companies co ON co.id=COALESCE(b.company_id,c.company_id)
                LEFT JOIN (SELECT bill_id,SUM(payment_amount) AS total_received FROM mt_bill_payments GROUP BY bill_id) payments ON payments.bill_id=b.id
                LEFT JOIN (SELECT bill_id,SUM(discount_amount) AS total_discount FROM mt_bill_discounts GROUP BY bill_id) discounts ON discounts.bill_id=b.id
                LEFT JOIN mt_bill_items bi ON bi.bill_id=b.id
                LEFT JOIN mt_task_orders task_order ON task_order.id=bi.task_order_id
                WHERE $clientScope AND " . recordOwnerWhere('b') . "
                    AND NOT EXISTS (SELECT 1 FROM mt_bill_status_updates deleted_status WHERE deleted_status.bill_id=b.id AND deleted_status.status_code='Deleted')
                GROUP BY b.id,b.bill_number,b.created_at,b.total_amount,b.client_id,c.customer_name,co.company_name,payments.total_received,discounts.total_discount
                HAVING balance_amount>0
                ORDER BY b.created_at,b.id");
            $stmt->execute($clientParams);
            jsonResponse(['success' => true, 'bills' => $stmt->fetchAll()]);
        }

        if ($action === 'add_bill_payment' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            $billId = (int)($_POST['bill_id'] ?? 0);
            $paymentAmount = round((float)($_POST['payment_amount'] ?? 0), 2);
            $discountAmount = round((float)($_POST['discount_amount'] ?? 0), 2);
            $paymentDateInput = trim((string)($_POST['payment_date'] ?? ''));
            $paymentMethod = trim((string)($_POST['payment_method'] ?? ''));
            $note = trim((string)($_POST['note'] ?? ''));
            $paymentDate = DateTime::createFromFormat('Y-m-d', $paymentDateInput);
            if ($billId < 1 || $paymentAmount < 0 || $discountAmount < 0
                || abs($paymentAmount * 100 - round($paymentAmount * 100)) > 1e-7
                || abs($discountAmount * 100 - round($discountAmount * 100)) > 1e-7
                || $paymentAmount + $discountAmount <= 0
                || !$paymentDate || $paymentDate->format('Y-m-d') !== $paymentDateInput) {
                jsonResponse(['success' => false, 'message' => 'Enter a valid payment, discount, and date.'], 422);
            }
            $pdo->beginTransaction();
            $billQuery = $pdo->prepare("SELECT b.id,b.total_amount,b.client_id,COALESCE(b.company_id,c.company_id) AS company_id,
                    (SELECT status_code FROM mt_bill_status_updates WHERE bill_id=b.id ORDER BY id DESC LIMIT 1) AS status_code
                FROM mt_bills b LEFT JOIN customers c ON c.id=b.client_id WHERE b.id=:id AND " . recordEditWhere('b') . " FOR UPDATE");
            $billQuery->execute(['id' => $billId]); $bill = $billQuery->fetch();
            if (!$bill) { $pdo->rollBack(); jsonResponse(['success' => false, 'message' => 'Bill not found.'], 404); }
            if (($bill['status_code'] ?? '') === 'Deleted') { $pdo->rollBack(); jsonResponse(['success' => false, 'message' => 'This bill is marked as Deleted and cannot receive payments.'], 422); }
            if (empty($bill['client_id'])) {
                $sourceClient=$pdo->prepare('SELECT task_order.client_id,c.company_id FROM mt_bill_items bi
                    INNER JOIN mt_task_orders task_order ON task_order.id=bi.task_order_id
                    INNER JOIN customers c ON c.id=task_order.client_id WHERE bi.bill_id=:bill_id ORDER BY bi.id LIMIT 1');
                $sourceClient->execute(['bill_id'=>$billId]); $linkedClient=$sourceClient->fetch();
                if ($linkedClient) {
                    $bill['client_id']=$linkedClient['client_id'];
                    $bill['company_id']=$bill['company_id'] ?: $linkedClient['company_id'];
                    $pdo->prepare('UPDATE mt_bills SET client_id=:client_id,company_id=COALESCE(company_id,:company_id) WHERE id=:id')
                        ->execute(['client_id'=>$bill['client_id'],'company_id'=>$linkedClient['company_id'],'id'=>$billId]);
                }
            }
            $sum = $pdo->prepare('SELECT COALESCE((SELECT SUM(payment_amount) FROM mt_bill_payments WHERE bill_id=:bill_paid),0) AS paid,
                COALESCE((SELECT SUM(discount_amount) FROM mt_bill_discounts WHERE bill_id=:bill_discount),0) AS discounted');
            $sum->execute(['bill_paid' => $billId, 'bill_discount' => $billId]); $totals = $sum->fetch();
            $balance = max(0, (float)$bill['total_amount'] - (float)$totals['paid'] - (float)$totals['discounted']);
            if ($paymentAmount + $discountAmount > $balance + 0.001) {
                $pdo->rollBack(); jsonResponse(['success' => false, 'message' => 'Payment and discount cannot exceed the current bill balance.'], 422);
            }
            $receiptId = null;
            if ($paymentAmount > 0) {
                if (empty($bill['client_id'])) {
                    $pdo->rollBack();
                    jsonResponse(['success'=>false,'message'=>'This bill has no linked client, so a money receipt cannot be created.'],422);
                }
                $receipt = $pdo->prepare('INSERT INTO mt_money_receipts (client_id,company_id,amount_total,payment_method,payment_date,note,created_by) VALUES (:client_id,:company_id,:amount,:method,:date,:note,:created_by)');
                $receipt->execute(['client_id'=>$bill['client_id'],'company_id'=>$bill['company_id'],'amount'=>number_format($paymentAmount,2,'.',''),'method'=>$paymentMethod ?: 'Cash','date'=>$paymentDateInput,'note'=>$note ?: null,'created_by'=>currentOwnerId()]);
                $receiptId=(int)$pdo->lastInsertId();
                $receiptNo='MT-RCPT-'.str_pad((string)$receiptId,4,'0',STR_PAD_LEFT);
                $pdo->prepare('UPDATE mt_money_receipts SET receipt_number=:number WHERE id=:id')->execute(['number'=>$receiptNo,'id'=>$receiptId]);
                $insert = $pdo->prepare('INSERT INTO mt_bill_payments (bill_id,payment_amount,payment_date,note,receipt_id,payment_method) VALUES (:bill_id,:amount,:payment_date,:note,:receipt,:method)');
                $insert->execute(['bill_id' => $billId, 'amount' => number_format($paymentAmount,2,'.',''), 'payment_date' => $paymentDateInput.' 00:00:00', 'note' => $note ?: null, 'receipt'=>$receiptId, 'method' => $paymentMethod ?: 'Cash']);
            }
            if ($discountAmount > 0) {
                $discount = $pdo->prepare('INSERT INTO mt_bill_discounts (bill_id,discount_amount,discount_date,note) VALUES (:bill_id,:amount,:discount_date,:note)');
                $discount->execute(['bill_id' => $billId, 'amount' => number_format($discountAmount,2,'.',''), 'discount_date' => $paymentDateInput, 'note' => $note ?: null]);
            }
            $newPaid = (float)$totals['paid'] + $paymentAmount;
            $newDiscount = (float)$totals['discounted'] + $discountAmount;
            $status = $newPaid + $newDiscount + 0.001 >= (float)$bill['total_amount'] ? 'Paid' : ($newPaid + $newDiscount > 0 ? 'Partially Paid' : 'Due');
            $statusInsert = $pdo->prepare('INSERT INTO mt_bill_status_updates (bill_id,status_code,received_amount,settled_short,note) VALUES (:bill_id,:status,:received,:settled,:note)');
            $statusInsert->execute(['bill_id'=>$billId,'status'=>$status,'received'=>number_format($newPaid,2,'.',''),'settled'=>($newDiscount>0 && $newPaid+$newDiscount+0.001 >= (float)$bill['total_amount'])?1:0,'note'=>$note]);
            $pdo->commit();
            jsonResponse(['success' => true, 'message' => 'Payment saved.', 'receipt_id'=>$receiptId]);
        }

        if ($action === 'set_bill_issue' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            $billId=(int)($_POST['bill_id']??0); $reason=trim((string)($_POST['issue_reason']??''));
            if($billId<1||$reason==='')jsonResponse(['success'=>false,'message'=>'Enter the issue details.'],422);
            $billQuery=$pdo->prepare("SELECT b.id,b.total_amount,(SELECT status_code FROM mt_bill_status_updates WHERE bill_id=b.id ORDER BY id DESC LIMIT 1) AS status_code FROM mt_bills b WHERE b.id=:id AND " . recordEditWhere('b'));$billQuery->execute(['id'=>$billId]);$bill=$billQuery->fetch();
            if(!$bill)jsonResponse(['success'=>false,'message'=>'Bill not found.'],404);
            if(($bill['status_code']??'')==='Deleted')jsonResponse(['success'=>false,'message'=>'This bill is marked as Deleted and cannot be updated.'],422);
            $sum=$pdo->prepare('SELECT COALESCE((SELECT SUM(payment_amount) FROM mt_bill_payments WHERE bill_id=:paid),0) AS paid,COALESCE((SELECT SUM(discount_amount) FROM mt_bill_discounts WHERE bill_id=:discounted),0) AS discounted');
            $sum->execute(['paid'=>$billId,'discounted'=>$billId]);$totals=$sum->fetch();
            $stmt=$pdo->prepare("INSERT INTO mt_bill_status_updates (bill_id,status_code,received_amount,settled_short,note) VALUES (:bill_id,'Issue',:received,0,:note)");
            $stmt->execute(['bill_id'=>$billId,'received'=>number_format((float)$totals['paid'],2,'.',''),'note'=>$reason]);
            jsonResponse(['success'=>true,'message'=>'Issue details saved.']);
        }

        if ($action === 'save_client_payment' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            $clientId = (int)($_POST['client_id'] ?? 0);
            $amount = round((float)($_POST['amount_total'] ?? 0), 2);
            $method = trim((string)($_POST['payment_method'] ?? ''));
            $dateInput = trim((string)($_POST['payment_date'] ?? ''));
            $note = trim((string)($_POST['note'] ?? ''));
            $allocations = json_decode((string)($_POST['allocations_json'] ?? ''), true);
            $date = DateTime::createFromFormat('Y-m-d', $dateInput);
            if ($clientId < 1 || $amount <= 0 || abs($amount*100-round($amount*100))>1e-7 || $method === ''
                || !$date || $date->format('Y-m-d') !== $dateInput || !is_array($allocations) || !$allocations) {
                jsonResponse(['success'=>false,'message'=>'Complete the client, amount, method, date, and bill allocations.'],422);
            }
            $clean = []; $allocated = 0.0;
            foreach ($allocations as $allocation) {
                $id=(int)($allocation['bill_id']??0); $value=round((float)($allocation['amount']??0),2);
                if ($id<1 || $value<=0 || abs($value*100-round($value*100))>1e-7 || isset($clean[$id])) jsonResponse(['success'=>false,'message'=>'Check the bill allocation amounts.'],422);
                $clean[$id]=$value; $allocated+=$value;
            }
            if (abs($allocated-$amount)>0.001) jsonResponse(['success'=>false,'message'=>'The allocated amounts must equal the total payment.'],422);
            $pdo->beginTransaction();
            $clientQuery=$pdo->prepare('SELECT id,company_id FROM customers WHERE id=:id AND ' . recordOwnerWhere('customers') . ' FOR UPDATE'); $clientQuery->execute(['id'=>$clientId]); $client=$clientQuery->fetch();
            if (!$client) { $pdo->rollBack(); jsonResponse(['success'=>false,'message'=>'Client not found.'],404); }
            $ids=array_keys($clean); $marks=implode(',',array_fill(0,count($ids),'?'));
            $companyId=(int)($client['company_id']??0);
            $billScope=$companyId>0?'COALESCE(b.company_id,bill_client.company_id)=?':'b.client_id=?';
            $billScopeValue=$companyId>0?$companyId:$clientId;
            $billQuery=$pdo->prepare("SELECT b.id,b.total_amount,COALESCE(payments.total_received,0) AS paid,COALESCE(discounts.total_discount,0) AS discounted
                FROM mt_bills b
                LEFT JOIN customers bill_client ON bill_client.id=b.client_id
                LEFT JOIN (SELECT bill_id,SUM(payment_amount) AS total_received FROM mt_bill_payments GROUP BY bill_id) payments ON payments.bill_id=b.id
                LEFT JOIN (SELECT bill_id,SUM(discount_amount) AS total_discount FROM mt_bill_discounts GROUP BY bill_id) discounts ON discounts.bill_id=b.id
                WHERE $billScope AND " . recordEditWhere('b') . " AND b.id IN ($marks)
                    AND NOT EXISTS (SELECT 1 FROM mt_bill_status_updates deleted_status WHERE deleted_status.bill_id=b.id AND deleted_status.status_code='Deleted') FOR UPDATE");
            $billQuery->execute(array_merge([$billScopeValue],$ids)); $billRows=$billQuery->fetchAll();
            if (count($billRows)!==count($clean)) { $pdo->rollBack(); jsonResponse(['success'=>false,'message'=>'Every selected bill must belong to this client or the same company.'],422); }
            $byId=[]; foreach($billRows as $row)$byId[(int)$row['id']]=$row;
            foreach($clean as $id=>$value) {
                $balance=max(0,(float)$byId[$id]['total_amount']-(float)$byId[$id]['paid']-(float)$byId[$id]['discounted']);
                if($value>$balance+0.001){$pdo->rollBack();jsonResponse(['success'=>false,'message'=>'An allocation exceeds the bill balance.'],422);}
            }
            $receipt=$pdo->prepare('INSERT INTO mt_money_receipts (client_id,company_id,amount_total,payment_method,payment_date,note,created_by) VALUES (:client_id,:company_id,:amount,:method,:date,:note,:created_by)');
            $receipt->execute(['client_id'=>$clientId,'company_id'=>$client['company_id'],'amount'=>number_format($amount,2,'.',''),'method'=>$method,'date'=>$dateInput,'note'=>$note?:null,'created_by'=>currentOwnerId()]);
            $receiptId=(int)$pdo->lastInsertId(); $receiptNo='MT-RCPT-'.str_pad((string)$receiptId,4,'0',STR_PAD_LEFT);
            $pdo->prepare('UPDATE mt_money_receipts SET receipt_number=:number WHERE id=:id')->execute(['number'=>$receiptNo,'id'=>$receiptId]);
            foreach($clean as $id=>$value){
                $pdo->prepare('INSERT INTO mt_bill_payments (bill_id,payment_amount,payment_date,note,receipt_id,payment_method) VALUES (:bill_id,:amount,:date,:note,:receipt,:method)')
                    ->execute(['bill_id'=>$id,'amount'=>number_format($value,2,'.',''),'date'=>$dateInput.' 00:00:00','note'=>$note?:null,'receipt'=>$receiptId,'method'=>$method]);
                $row=$byId[$id]; $received=(float)$row['paid']+$value; $discounted=(float)$row['discounted'];
                $status=$received+$discounted+0.001 >= (float)$row['total_amount'] ? 'Paid' : 'Partially Paid';
                $pdo->prepare('INSERT INTO mt_bill_status_updates (bill_id,status_code,received_amount,settled_short,note) VALUES (:bill_id,:status,:received,0,:note)')
                    ->execute(['bill_id'=>$id,'status'=>$status,'received'=>number_format($received,2,'.',''),'note'=>$note]);
            }
            $pdo->commit();
            jsonResponse(['success'=>true,'receipt_id'=>$receiptId,'receipt_number'=>$receiptNo]);
        }

        if ($action === 'list_bills') {
            $term = trim((string)($_GET['q'] ?? ''));
            $stmt = $pdo->prepare("SELECT b.id,b.bill_number,b.reference_number,b.subject,b.total_amount,b.bill_date,b.created_at,c.customer_name,co.company_name, " . recordEditFlagSql('b','bills') . ', ' . recordDeleteFlagSql('b') . ",
                    COALESCE(b.company_id,c.company_id) AS company_id,
                    CASE WHEN status.status_code='Deleted' THEN 'Deleted'
                         WHEN COALESCE(status.settled_short,0)=1 OR (b.total_amount>0 AND COALESCE(payments.total_received,0)+COALESCE(discounts.total_discount,0)>=b.total_amount) THEN 'Paid'
                         WHEN COALESCE(status.status_code,'Due')='Issue' THEN 'Issue'
                         WHEN COALESCE(payments.total_received,0)+COALESCE(discounts.total_discount,0)>0 THEN 'Partially Paid' ELSE 'Due' END AS status_code,
                    COALESCE(status.settled_short,0) AS settled_short,
                    COALESCE(payments.total_received,0) AS received_amount,
                    COALESCE(discounts.total_discount,0) AS discount_amount,
                    status.note AS status_note,
                    COUNT(DISTINCT CONCAT_WS(CHAR(31),LOWER(TRIM(bi.item_name)),LOWER(TRIM(COALESCE(bi.item_description,''))),LOWER(TRIM(COALESCE(bi.size_text,''))),LOWER(TRIM(bi.unit)))) AS item_count,
                    GROUP_CONCAT(DISTINCT COALESCE(NULLIF(task_order.to_number,''),task_order.project_name) ORDER BY task_order.id SEPARATOR ', ') AS task_order_references
                FROM mt_bills b
                LEFT JOIN customers c ON c.id=b.client_id
                LEFT JOIN companies co ON co.id=COALESCE(b.company_id,c.company_id)
                LEFT JOIN (SELECT current_status.* FROM mt_bill_status_updates current_status
                    INNER JOIN (SELECT bill_id,MAX(id) AS latest_id FROM mt_bill_status_updates GROUP BY bill_id) latest ON latest.latest_id=current_status.id) status ON status.bill_id=b.id
                LEFT JOIN (SELECT bill_id,SUM(payment_amount) AS total_received FROM mt_bill_payments GROUP BY bill_id) payments ON payments.bill_id=b.id
                LEFT JOIN (SELECT bill_id,SUM(discount_amount) AS total_discount FROM mt_bill_discounts GROUP BY bill_id) discounts ON discounts.bill_id=b.id
                LEFT JOIN mt_bill_items bi ON bi.bill_id=b.id
                LEFT JOIN mt_task_orders task_order ON task_order.id=bi.task_order_id
                WHERE " . recordOwnerWhere('b') . " AND (b.bill_number LIKE :bill_term OR b.subject LIKE :subject_term OR c.customer_name LIKE :client_term OR COALESCE(co.company_name,'') LIKE :company_term)
                GROUP BY b.id,b.bill_number,b.reference_number,b.subject,b.total_amount,b.bill_date,b.created_at,c.customer_name,co.company_name,b.company_id,c.company_id,
                    status.status_code,status.settled_short,status.note,payments.total_received,discounts.total_discount
                ORDER BY b.created_at DESC,b.id DESC");
            $like = '%' . $term . '%';
            $stmt->execute(['bill_term' => $like, 'subject_term' => $like, 'client_term' => $like, 'company_term' => $like]);
            $bills=$stmt->fetchAll();$billIds=array_map('intval',array_column($bills,'id'));
            if($billIds){$marks=implode(',',array_fill(0,count($billIds),'?'));$refStmt=$pdo->prepare("SELECT DISTINCT bi.bill_id,t.id,t.to_number,t.project_name FROM mt_bill_items bi INNER JOIN mt_task_orders t ON t.id=bi.task_order_id WHERE bi.bill_id IN ($marks) ORDER BY t.id");$refStmt->execute($billIds);$byBill=[];foreach($refStmt->fetchAll() as $ref)$byBill[(int)$ref['bill_id']][]=['id'=>(int)$ref['id'],'label'=>$ref['to_number']?:$ref['project_name']];foreach($bills as &$bill)$bill['task_order_records']=$byBill[(int)$bill['id']]??[];unset($bill);}
            jsonResponse(['success' => true, 'bills' => $bills]);
        }

        if ($action === 'get_bill') {
            $stmt = $pdo->prepare("SELECT b.*, c.customer_name, co.company_name, co.address AS company_address, COALESCE(b.company_id,c.company_id) AS receiving_company_id, " . recordEditFlagSql('b','bills') . ', ' . recordDeleteFlagSql('b') . ",
                    CASE WHEN status.status_code='Deleted' THEN 'Deleted'
                         WHEN COALESCE(status.settled_short,0)=1 OR (b.total_amount>0 AND COALESCE(payments.total_received,0)+COALESCE(discounts.total_discount,0)>=b.total_amount) THEN 'Paid'
                         WHEN COALESCE(status.status_code,'Due')='Issue' THEN 'Issue'
                         WHEN COALESCE(payments.total_received,0)+COALESCE(discounts.total_discount,0)>0 THEN 'Partially Paid' ELSE 'Due' END AS status_code,
                    COALESCE(status.settled_short,0) AS settled_short,
                    COALESCE(payments.total_received,0) AS received_amount,
                    COALESCE(discounts.total_discount,0) AS discount_amount,
                    GREATEST(b.total_amount-COALESCE(payments.total_received,0)-COALESCE(discounts.total_discount,0),0) AS balance_amount,
                    status.follow_up_at, status.note AS status_note, status.created_at AS status_updated_at
                FROM mt_bills b
                LEFT JOIN customers c ON c.id=b.client_id
                LEFT JOIN companies co ON co.id=COALESCE(b.company_id,c.company_id)
                LEFT JOIN (SELECT current_status.* FROM mt_bill_status_updates current_status
                    INNER JOIN (SELECT bill_id,MAX(id) AS latest_id FROM mt_bill_status_updates GROUP BY bill_id) latest
                        ON latest.latest_id=current_status.id) status ON status.bill_id=b.id
                LEFT JOIN (SELECT bill_id,SUM(payment_amount) AS total_received FROM mt_bill_payments GROUP BY bill_id) payments ON payments.bill_id=b.id
                LEFT JOIN (SELECT bill_id,SUM(discount_amount) AS total_discount FROM mt_bill_discounts GROUP BY bill_id) discounts ON discounts.bill_id=b.id
                WHERE b.id=:id AND " . recordOwnerWhere('b') . " LIMIT 1");
            $stmt->execute(['id' => (int)($_GET['id'] ?? 0)]);
            $bill = $stmt->fetch();
            if (!$bill) jsonResponse(['success' => false, 'message' => 'Bill not found.'], 404);
            $stmt = $pdo->prepare("SELECT bi.*, task_order.to_number, task_order.project_name,
                    poi.quantity AS task_order_quantity,poi.total_units AS task_order_total_units
                FROM mt_bill_items bi INNER JOIN mt_task_orders task_order ON task_order.id=bi.task_order_id
                LEFT JOIN mt_task_order_items poi ON poi.id=bi.task_order_item_id
                WHERE bi.bill_id=:id ORDER BY bi.serial_no, bi.id");
            $stmt->execute(['id' => $bill['id']]);
            $bill['items'] = $stmt->fetchAll();
            $signatures=$pdo->prepare('SELECT s.prepared_employee_id,s.checked_employee_id,
                p.employee_name AS prepared_name,p.designation AS prepared_designation,p.mobile AS prepared_mobile,
                c.employee_name AS checked_name,c.designation AS checked_designation
                FROM mt_bill_signatories s LEFT JOIN employees p ON p.id=s.prepared_employee_id
                LEFT JOIN employees c ON c.id=s.checked_employee_id WHERE s.bill_id=?');
            $signatures->execute([$bill['id']]);$bill['signatories']=$signatures->fetch()?:null;
            $bill['receiving_methods'] = receivingMethodsForCompany($pdo,(int)($bill['receiving_company_id']??0));
            $stmt = $pdo->prepare('SELECT id,status_code,received_amount,settled_short,follow_up_at,note,created_at
                FROM mt_bill_status_updates WHERE bill_id=:id ORDER BY id DESC');
            $stmt->execute(['id' => $bill['id']]);
            $bill['status_history'] = $stmt->fetchAll();
            $stmt = $pdo->prepare('SELECT id,payment_amount,payment_date,note,payment_method,created_at
                FROM mt_bill_payments WHERE bill_id=:id ORDER BY payment_date DESC,id DESC');
            $stmt->execute(['id' => $bill['id']]);
            $bill['payment_history'] = $stmt->fetchAll();
            $stmt = $pdo->prepare('SELECT id,discount_amount,discount_date,note,created_at FROM mt_bill_discounts WHERE bill_id=:id ORDER BY discount_date DESC,id DESC');
            $stmt->execute(['id' => $bill['id']]);
            $bill['discount_history'] = $stmt->fetchAll();
            jsonResponse(['success' => true, 'bill' => $bill]);
        }

        if ($action === 'list_bill_signatories') {
            $billId=(int)($_GET['bill_id']??0);
            if(!$billId||!canEditAppRecord($pdo,'bills',$billId)||!appCan($pdo,'employees','view'))
                jsonResponse(['success'=>false,'message'=>'Bill edit and employee view access are required.'],403);
            $q=$pdo->query('SELECT e.id,e.employee_name,e.designation,e.mobile FROM employees e WHERE '.recordOwnerWhere('e').' ORDER BY e.employee_name');
            jsonResponse(['success'=>true,'employees'=>$q->fetchAll()]);
        }
        if ($action === 'save_bill_signatories' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            $billId=(int)($_POST['bill_id']??0);
            if(!$billId||!canEditAppRecord($pdo,'bills',$billId)||!appCan($pdo,'employees','view'))
                jsonResponse(['success'=>false,'message'=>'Bill edit and employee view access are required.'],403);
            $slot=(string)($_POST['slot']??'');$employeeId=(int)($_POST['employee_id']??0);
            $column=['prepared'=>'prepared_employee_id','checked'=>'checked_employee_id'][$slot]??null;
            if(!$column||$employeeId<0)jsonResponse(['success'=>false,'message'=>'Invalid signature selection.'],422);
            $pdo->beginTransaction();
            $q=$pdo->prepare('SELECT e.id FROM employees e WHERE e.id=? AND '.recordOwnerWhere('e').' FOR UPDATE');
            if($employeeId){
                $q->execute([$employeeId]);if(!$q->fetchColumn()){$pdo->rollBack();jsonResponse(['success'=>false,'message'=>'Selected employee is unavailable.'],422);}
            }
            $pdo->prepare("INSERT INTO mt_bill_signatories (bill_id,$column) VALUES (?,?)
                ON DUPLICATE KEY UPDATE $column=VALUES($column)")->execute([$billId,$employeeId?:null]);
            $pdo->commit();jsonResponse(['success'=>true]);
        }
        if ($action === 'save_bill_vat' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            $id=(int)($_POST['id']??0);
            $value=(string)($_POST['vat_included']??'');
            if($id<1 || !in_array($value,['0','1'],true)) jsonResponse(['success'=>false,'message'=>'Invalid VAT setting.'],422);
            if(!canEditAppRecord($pdo,'bills',$id)) jsonResponse(['success'=>false,'message'=>'You do not have edit access to this bill.'],403);
            $stmt=$pdo->prepare('UPDATE mt_bills SET vat_included=:vat WHERE id=:id');
            $stmt->execute(['vat'=>(int)$value,'id'=>$id]);
            jsonResponse(['success'=>true,'vat_included'=>(int)$value]);
        }

        if ($action === 'list_bill_edit_orders') {
            $billId=(int)($_GET['bill_id']??0);
            if(!$billId||!canEditAppRecord($pdo,'bills',$billId))
                jsonResponse(['success'=>false,'message'=>'Bill edit access is required.'],403);
            if(!empty($_GET['clients'])){
                $q=$pdo->query("SELECT c.id,c.customer_name,co.company_name FROM customers c
                    INNER JOIN companies co ON co.id=c.company_id WHERE ".recordOwnerWhere('c')." ORDER BY co.company_name,c.customer_name");
                jsonResponse(['success'=>true,'clients'=>$q->fetchAll()]);
            }
            if(!appCan($pdo,'task_orders','view'))
                jsonResponse(['success'=>false,'message'=>'Task Order view access is required.'],403);
            $q=$pdo->prepare("SELECT id,company_id,client_id FROM mt_bills WHERE id=?");
            $q->execute([$billId]);$bill=$q->fetch();
            if(!$bill)jsonResponse(['success'=>false,'message'=>'Bill not found.'],404);
            $clientId=(int)($_GET['client_id']??$bill['client_id']);
            $q=$pdo->prepare("SELECT c.company_id FROM customers c WHERE c.id=? AND ".recordOwnerWhere('c'));
            $q->execute([$clientId]);$scopeId=(int)$q->fetchColumn();
            if(!$scopeId)jsonResponse(['success'=>false,'message'=>'Select an accessible client.'],422);
            $scope='c.company_id=?';
            $q=$pdo->prepare("SELECT t.id,t.to_number,t.project_name FROM mt_task_orders t
                INNER JOIN customers c ON c.id=t.client_id WHERE ".recordOwnerWhere('t')." AND $scope ORDER BY t.id DESC");
            $q->execute([$scopeId]);jsonResponse(['success'=>true,'orders'=>$q->fetchAll()]);
        }

        if ($action === 'save_bill_correction' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            $billId=(int)($_POST['bill_id']??0);
            $rows=json_decode((string)($_POST['items_json']??''),true);
            if($billId<1||!is_array($rows))jsonResponse(['success'=>false,'message'=>'The bill correction data is invalid.'],422);
            $pdo->beginTransaction();
            $billQuery=$pdo->prepare("SELECT b.id,b.company_id,b.client_id,b.total_amount,(SELECT status_code FROM mt_bill_status_updates WHERE bill_id=b.id ORDER BY id DESC LIMIT 1) AS status_code FROM mt_bills b WHERE b.id=:id AND " . recordEditWhere('b') . " FOR UPDATE");
            $billQuery->execute(['id'=>$billId]);$bill=$billQuery->fetch();
            if(!$bill){$pdo->rollBack();jsonResponse(['success'=>false,'message'=>'Bill not found.'],404);}
            if(($bill['status_code']??'')==='Deleted'){$pdo->rollBack();jsonResponse(['success'=>false,'message'=>'This bill is marked as Deleted and cannot be corrected. Create a new bill instead.'],422);}
            $number=trim((string)($_POST['bill_number']??''));
            $subject=trim((string)($_POST['subject']??''));
            $date=(string)($_POST['bill_date']??'');
            $dateValue=DateTimeImmutable::createFromFormat('!Y-m-d',$date);
            $vat=(string)($_POST['vat_included']??'');
            $clientId=(int)($_POST['client_id']??0);
            if($number===''||mb_strlen($number)>40||$subject===''||mb_strlen($subject)>255
                ||!$dateValue||$dateValue->format('Y-m-d')!==$date||!in_array($vat,['0','1'],true)){
                $pdo->rollBack();jsonResponse(['success'=>false,'message'=>'Enter a valid bill number, subject, date and VAT setting.'],422);
            }
            $clientQuery=$pdo->prepare('SELECT c.company_id FROM customers c WHERE c.id=? AND '.recordOwnerWhere('c').' FOR UPDATE');
            $clientQuery->execute([$clientId]);$companyId=(int)$clientQuery->fetchColumn();
            if(!$companyId){$pdo->rollBack();jsonResponse(['success'=>false,'message'=>'Select an accessible client with a company.'],422);}
            $duplicate=$pdo->prepare('SELECT id FROM mt_bills WHERE company_id=? AND bill_number=? AND id<>? LIMIT 1 FOR UPDATE');
            $duplicate->execute([$companyId,$number,$billId]);
            if($duplicate->fetchColumn()){$pdo->rollBack();jsonResponse(['success'=>false,'message'=>'This bill number is already used by this company.'],409);}
            $bill['company_id']=$companyId;$bill['client_id']=$clientId;
            $lineQuery=$pdo->prepare('SELECT bi.id,bi.task_order_id,bi.task_order_item_id,bi.item_name,bi.item_description,bi.size_text,bi.unit,bi.quantity,bi.total_units,poi.quantity AS task_order_quantity,poi.total_units AS task_order_total_units
                FROM mt_bill_items bi LEFT JOIN mt_task_order_items poi ON poi.id=bi.task_order_item_id
                WHERE bi.bill_id=:bill_id FOR UPDATE');
            $lineQuery->execute(['bill_id'=>$billId]);$existing=$lineQuery->fetchAll();
            
            $existingById=[];$usedSources=[];
            foreach($existing as $line){$existingById[(int)$line['id']]=$line;
                if($line['task_order_item_id'])$usedSources[(int)$line['task_order_item_id']]=true;}
            $seen=[];$newTotal=0.0;$updates=[];$removeIds=[];$inserts=[];$sourceQuantities=[];$remainingOrders=[];
            $readFields=static function(array $row): ?array {
                $name=trim((string)($row['item_name']??''));$description=trim((string)($row['item_description']??''));
                $size=trim((string)($row['size_text']??''));$unit=trim((string)($row['unit']??''));
                $factor=$row['units_per_quantity']??null;
                if($name===''||mb_strlen($name)>190||$unit===''||mb_strlen($unit)>40||mb_strlen($size)>100
                    ||mb_strlen($description)>65535||!is_numeric($factor)||!is_finite((float)$factor)||(float)$factor<=0||(float)$factor>1000000)return null;
                return ['item_name'=>$name,'item_description'=>$description,'size_text'=>$size,'unit'=>$unit,'factor'=>(float)$factor];
            };
            foreach($rows as $row){
                $lineId=(int)($row['id']??0);$line=$existingById[$lineId]??null;
                if($lineId===0){
                    if(!empty($row['remove']))continue;
                    $qty=$row['quantity']??null;$rate=$row['unit_rate']??null;
                    if(!is_numeric($qty)||!is_numeric($rate)||(float)$qty<=0||(float)$rate<0
                        ||abs((float)$qty*100-round((float)$qty*100))>1e-7||abs((float)$rate*100-round((float)$rate*100))>1e-7){
                        $pdo->rollBack();jsonResponse(['success'=>false,'message'=>'Enter valid quantities and rates for new items.'],422);
                    }
                    $orderId=(int)($row['task_order_id']??0);$sourceId=(int)($row['task_order_item_id']??0);
                    $orderQuery=$pdo->prepare("SELECT t.id,t.client_id,c.company_id FROM mt_task_orders t
                        INNER JOIN customers c ON c.id=t.client_id WHERE t.id=? AND ".recordOwnerWhere('t')." FOR UPDATE");
                    $orderQuery->execute([$orderId]);$order=$orderQuery->fetch();
                    if(!appCan($pdo,'task_orders','view')||!$order||((int)$bill['company_id']>0
                        ?(int)$order['company_id']!==(int)$bill['company_id']:(int)$order['client_id']!==(int)$bill['client_id'])){
                        $pdo->rollBack();jsonResponse(['success'=>false,'message'=>'Select a Task Order belonging to this bill company.'],422);
                    }
                    $qty=round((float)$qty,2);$rate=round((float)$rate,2);
                    if($sourceId>0){
                        if(isset($usedSources[$sourceId])){$pdo->rollBack();jsonResponse(['success'=>false,'message'=>'This Task Order item is already on the bill. Edit its quantity instead.'],422);}
                        $usedSources[$sourceId]=true;
                        $q=$pdo->prepare('SELECT * FROM mt_task_order_items WHERE id=? AND task_order_id=? FOR UPDATE');
                        $q->execute([$sourceId,$orderId]);$source=$q->fetch();
                        if(!$source){$pdo->rollBack();jsonResponse(['success'=>false,'message'=>'Task Order item not found.'],422);}
                        $name=$source['item_name'];$description=$source['item_description'];$size=$source['size_text'];$unit=$source['unit'];
                        $factor=(float)$source['quantity']>0?(float)$source['total_units']/(float)$source['quantity']:0;
                    }
                    $fields=$readFields($row);
                    if(!$fields){$pdo->rollBack();jsonResponse(['success'=>false,'message'=>'Enter a valid item name, unit and total units.'],422);}
                    ['item_name'=>$name,'item_description'=>$description,'size_text'=>$size,'unit'=>$unit,'factor'=>$factor]=$fields;
                    $remainingOrders[$orderId]=true;
                    $units=round((float)$factor*$qty,3);$amount=round($units*$rate,2);
                    $inserts[]=['task_order_id'=>$orderId,'task_order_item_id'=>$sourceId?:null,'item_name'=>$name,
                        'item_description'=>$description,'size_text'=>$size,'quantity'=>$qty,'unit'=>$unit,
                        'total_units'=>$units,'unit_rate'=>$rate,'line_total'=>$amount];
                    if($sourceId)$sourceQuantities[$sourceId]=($sourceQuantities[$sourceId]??0)+$qty;
                    $newTotal+=$amount;continue;
                }
                if(!$line||isset($seen[$lineId])){$pdo->rollBack();jsonResponse(['success'=>false,'message'=>'A bill item is invalid or repeated.'],422);}
                $seen[$lineId]=true;
                if(!empty($row['remove'])){$removeIds[]=$lineId;continue;}
                $qtyInput=$row['quantity']??'';$rateInput=$row['unit_rate']??'';
                if(is_string($qtyInput)&&trim($qtyInput)==='')$qtyInput='0';
                if(!is_numeric($qtyInput)||!is_numeric($rateInput)||(float)$qtyInput<0||(float)$rateInput<0
                    ||abs((float)$qtyInput*100-round((float)$qtyInput*100))>1e-7
                    ||abs((float)$rateInput*100-round((float)$rateInput*100))>1e-7){
                    $pdo->rollBack();jsonResponse(['success'=>false,'message'=>'Enter valid quantities and unit rates with up to two decimal places.'],422);
                }
                $quantity=round((float)$qtyInput,2);$rate=round((float)$rateInput,2);
                if($quantity<=0){$removeIds[]=$lineId;continue;}
                $fields=$readFields($row);
                if(!$fields){$pdo->rollBack();jsonResponse(['success'=>false,'message'=>'Enter a valid item name, unit and total units.'],422);}
                $unitsPerQuantity=$fields['factor'];unset($fields['factor']);
                $remainingOrders[(int)$line['task_order_id']]=true;
                $units=round($unitsPerQuantity*$quantity,3);$amount=round($units*$rate,2);
                $updates[]=$fields+['id'=>$lineId,'quantity'=>$quantity,'total_units'=>$units,'unit_rate'=>$rate,'line_total'=>$amount];
                $newTotal+=$amount;
                $sourceId=(int)($line['task_order_item_id']??0);
                if($sourceId)$sourceQuantities[$sourceId]=($sourceQuantities[$sourceId]??0)+$quantity;
            }
            if(count($seen)!==count($existing)){$pdo->rollBack();jsonResponse(['success'=>false,'message'=>'Reload the bill before saving corrections.'],409);}
            foreach(array_keys($remainingOrders) as $orderId){
                $q=$pdo->prepare('SELECT c.company_id FROM mt_task_orders t INNER JOIN customers c ON c.id=t.client_id WHERE t.id=? FOR UPDATE');
                $q->execute([$orderId]);
                if((int)$q->fetchColumn()!==$companyId){
                    $pdo->rollBack();jsonResponse(['success'=>false,'message'=>'Remove items from the previous company before changing the bill client.'],422);
                }
            }
            foreach($sourceQuantities as $sourceId=>$qty){
                $q=$pdo->prepare('SELECT quantity FROM mt_task_order_items WHERE id=? FOR UPDATE');$q->execute([$sourceId]);$ordered=$q->fetchColumn();
                $q=$pdo->prepare('SELECT COALESCE(SUM(quantity),0) FROM mt_bill_items WHERE task_order_item_id=? AND bill_id<>?');
                $q->execute([$sourceId,$billId]);$other=(float)$q->fetchColumn();
                if($ordered===false||$qty+$other>(float)$ordered+0.00001){
                    $pdo->rollBack();jsonResponse(['success'=>false,'message'=>'A billed quantity exceeds the available Task Order quantity.'],422);
                }
            }
            $newTotal=round($newTotal,2);
            $paymentQuery=$pdo->prepare('SELECT COALESCE((SELECT SUM(payment_amount) FROM mt_bill_payments WHERE bill_id=:paid),0) AS received,
                COALESCE((SELECT SUM(discount_amount) FROM mt_bill_discounts WHERE bill_id=:discounted),0) AS discounted,
                COALESCE((SELECT settled_short FROM mt_bill_status_updates WHERE bill_id=:status_bill ORDER BY id DESC LIMIT 1),0) AS settled_short,
                (SELECT COUNT(*) FROM mt_bill_payments WHERE bill_id=:payment_count_bill) AS payment_count,
                (SELECT COUNT(*) FROM mt_bill_discounts WHERE bill_id=:discount_count_bill) AS discount_count');
            $paymentQuery->execute(['paid'=>$billId,'discounted'=>$billId,'status_bill'=>$billId,'payment_count_bill'=>$billId,'discount_count_bill'=>$billId]);$financial=$paymentQuery->fetch();
            $credited=round((float)$financial['received']+(float)$financial['discounted'],2);
            $oldTotal=round((float)$bill['total_amount'],2);
            $willDelete=count($updates)===0 && count($inserts)===0 && $newTotal<0.005;
            if($willDelete && ((int)$financial['payment_count']>0 || (int)$financial['discount_count']>0)){
                $pdo->rollBack();jsonResponse(['success'=>false,'message'=>'A bill with recorded payments or discounts cannot be marked as Deleted.'],422);
            }
            $isPaid=(bool)$financial['settled_short']||($oldTotal>0&&$credited+0.001>=$oldTotal);
            if($isPaid&&abs($newTotal-$oldTotal)>0.001){$pdo->rollBack();jsonResponse(['success'=>false,'message'=>'This bill is fully paid. You may correct its item details, but the bill total must remain unchanged.'],422);}
            if(!$isPaid&&$newTotal+0.001<$credited){$pdo->rollBack();jsonResponse(['success'=>false,'message'=>'The corrected bill total cannot be lower than the amount already received and discounted.'],422);}
            $update=$pdo->prepare('UPDATE mt_bill_items SET item_name=:item_name,item_description=:item_description,size_text=:size_text,unit=:unit,quantity=:quantity,total_units=:total_units,unit_rate=:unit_rate,line_total=:line_total WHERE id=:id AND bill_id=:bill_id');
            foreach($updates as $values)$update->execute($values+['bill_id'=>$billId]);
            if($inserts){
                $q=$pdo->prepare('SELECT COALESCE(MAX(serial_no),0) FROM mt_bill_items WHERE bill_id=?');$q->execute([$billId]);$serial=(int)$q->fetchColumn();
                $insert=$pdo->prepare('INSERT INTO mt_bill_items (bill_id,serial_no,task_order_id,task_order_item_id,item_name,item_description,size_text,quantity,unit,total_units,unit_rate,line_total)
                    VALUES (:bill_id,:serial_no,:task_order_id,:task_order_item_id,:item_name,:item_description,:size_text,:quantity,:unit,:total_units,:unit_rate,:line_total)');
                foreach($inserts as $values)$insert->execute($values+['bill_id'=>$billId,'serial_no'=>++$serial]);
            }
            if($removeIds){$marks=implode(',',array_fill(0,count($removeIds),'?'));$delete=$pdo->prepare("DELETE FROM mt_bill_items WHERE bill_id=? AND id IN ($marks)");$delete->execute(array_merge([$billId],$removeIds));}
            if(array_key_exists('po_number',$_POST)){
                $poNumber=trim((string)$_POST['po_number']);
                if(mb_strlen($poNumber,'UTF-8')>100){$pdo->rollBack();jsonResponse(['success'=>false,'message'=>'PO number must be 100 characters or fewer.'],422);}
                $pdo->prepare('UPDATE mt_bills SET po_number=? WHERE id=?')->execute([$poNumber!==''?$poNumber:null,$billId]);
            }
            $pdo->prepare('UPDATE mt_bills SET bill_number=?,subject=?,company_id=?,client_id=?,bill_date=?,vat_included=?,total_amount=? WHERE id=?')
                ->execute([$number,$subject,$companyId,$clientId,$date,(int)$vat,number_format($newTotal,2,'.',''),$billId]);
            if($willDelete){
                $pdo->prepare("INSERT INTO mt_bill_status_updates (bill_id,status_code,received_amount,settled_short,note) VALUES (:bill_id,'Deleted',0,0,:note)")
                    ->execute(['bill_id'=>$billId,'note'=>'All bill items were removed. Bill retained for records.']);
            }
            $pdo->commit();
            jsonResponse(['success'=>true,'message'=>$willDelete?'Bill marked as Deleted and retained for records.':'Bill correction saved.','total_amount'=>number_format($newTotal,2,'.',''),'status_code'=>$willDelete?'Deleted':null]);
        }

        if ($action === 'delete_money_receipt' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            $receiptId=(int)($_POST['id']??0);
            $reason=trim((string)($_POST['delete_reason']??''));
            if($receiptId<1||$reason==='')jsonResponse(['success'=>false,'message'=>'Enter why this receipt is being deleted.'],422);
            if(mb_strlen($reason)>2000)jsonResponse(['success'=>false,'message'=>'The deletion note must be 2,000 characters or fewer.'],422);
            $pdo->beginTransaction();
            $receiptQuery=$pdo->prepare('SELECT id,receipt_number,deleted_at FROM mt_money_receipts r WHERE r.id=:id AND '.recordOwnerWhere('r').' FOR UPDATE');
            $receiptQuery->execute(['id'=>$receiptId]);$receipt=$receiptQuery->fetch();
            if(!$receipt){$pdo->rollBack();jsonResponse(['success'=>false,'message'=>'Receipt not found.'],404);}
            if(!empty($receipt['deleted_at'])){$pdo->rollBack();jsonResponse(['success'=>false,'message'=>'This receipt has already been deleted.'],422);}
            $billIdsQuery=$pdo->prepare('SELECT DISTINCT bill_id FROM mt_bill_payments WHERE receipt_id=:receipt_id');
            $billIdsQuery->execute(['receipt_id'=>$receiptId]);$billIds=array_map('intval',$billIdsQuery->fetchAll(PDO::FETCH_COLUMN));
            $pdo->prepare("INSERT INTO mt_money_receipt_payment_archive (payment_id,receipt_id,bill_id,bill_number,payment_amount,payment_date,payment_method,payment_note)
                SELECT p.id,p.receipt_id,p.bill_id,b.bill_number,p.payment_amount,p.payment_date,p.payment_method,p.note
                FROM mt_bill_payments p INNER JOIN mt_bills b ON b.id=p.bill_id WHERE p.receipt_id=:receipt_id")
                ->execute(['receipt_id'=>$receiptId]);
            $pdo->prepare('DELETE FROM mt_bill_payments WHERE receipt_id=:receipt_id')->execute(['receipt_id'=>$receiptId]);
            foreach($billIds as $billId){
                $financialQuery=$pdo->prepare("SELECT b.total_amount,
                        COALESCE((SELECT SUM(payment_amount) FROM mt_bill_payments WHERE bill_id=b.id),0) AS received,
                        COALESCE((SELECT SUM(discount_amount) FROM mt_bill_discounts WHERE bill_id=b.id),0) AS discounted,
                        (SELECT status_code FROM mt_bill_status_updates WHERE bill_id=b.id ORDER BY id DESC LIMIT 1) AS old_status
                    FROM mt_bills b WHERE b.id=:id FOR UPDATE");
                $financialQuery->execute(['id'=>$billId]);$financial=$financialQuery->fetch();
                if(!$financial||$financial['old_status']==='Deleted')continue;
                $credited=(float)$financial['received']+(float)$financial['discounted'];
                $status=$credited+0.001>=(float)$financial['total_amount']&&(float)$financial['total_amount']>0?'Paid':(($financial['old_status']==='Issue')?'Issue':($credited>0?'Partially Paid':'Due'));
                $statusNote='Payment removed with deleted receipt '.($receipt['receipt_number']?:('#'.$receiptId)).'. Reason: '.$reason;
                $pdo->prepare('INSERT INTO mt_bill_status_updates (bill_id,status_code,received_amount,settled_short,note) VALUES (:bill_id,:status,:received,0,:note)')
                    ->execute(['bill_id'=>$billId,'status'=>$status,'received'=>number_format((float)$financial['received'],2,'.',''),'note'=>$statusNote]);
            }
            $pdo->prepare('UPDATE mt_money_receipts SET deleted_at=NOW(),deleted_by=:user_id,delete_reason=:reason WHERE id=:id AND deleted_at IS NULL')
                ->execute(['user_id'=>currentOwnerId(),'reason'=>$reason,'id'=>$receiptId]);
            $pdo->commit();
            jsonResponse(['success'=>true,'message'=>'Receipt deleted, its payment allocations were reversed, and the reason was saved.','id'=>$receiptId,'receipt_id'=>$receiptId,'receipt_number'=>$receipt['receipt_number']]);
        }

        if ($action === 'get_money_receipt') {
            $stmt=$pdo->prepare("SELECT r.*,c.customer_name,co.company_name FROM mt_money_receipts r
                INNER JOIN customers c ON c.id=r.client_id LEFT JOIN companies co ON co.id=r.company_id
                WHERE r.id=:id AND " . recordOwnerWhere('r') . " LIMIT 1");
            $stmt->execute(['id'=>(int)($_GET['id']??0)]); $receipt=$stmt->fetch();
            if(!$receipt)jsonResponse(['success'=>false,'message'=>'Receipt not found.'],404);
            if(!empty($receipt['deleted_at'])){
                $stmt=$pdo->prepare("SELECT archived.payment_amount,archived.payment_date,archived.payment_method,archived.payment_note AS note,
                        archived.bill_id,archived.bill_number,COALESCE(b.total_amount,0) AS total_amount,
                        GROUP_CONCAT(DISTINCT task_order.project_name ORDER BY task_order.id SEPARATOR ', ') AS bill_name
                    FROM mt_money_receipt_payment_archive archived LEFT JOIN mt_bills b ON b.id=archived.bill_id
                    LEFT JOIN mt_bill_items bi ON bi.bill_id=b.id LEFT JOIN mt_task_orders task_order ON task_order.id=bi.task_order_id
                    WHERE archived.receipt_id=:receipt_id
                    GROUP BY archived.id,archived.payment_amount,archived.payment_date,archived.payment_method,archived.payment_note,archived.bill_id,archived.bill_number,b.total_amount
                    ORDER BY archived.bill_number");
            }else{
                $stmt=$pdo->prepare("SELECT p.payment_amount,p.payment_date,p.payment_method,p.note,b.id AS bill_id,b.bill_number,b.total_amount,
                    GROUP_CONCAT(DISTINCT task_order.project_name ORDER BY task_order.id SEPARATOR ', ') AS bill_name
                    FROM mt_bill_payments p INNER JOIN mt_bills b ON b.id=p.bill_id
                    LEFT JOIN mt_bill_items bi ON bi.bill_id=b.id LEFT JOIN mt_task_orders task_order ON task_order.id=bi.task_order_id
                    WHERE p.receipt_id=:receipt_id GROUP BY p.id,p.payment_amount,p.payment_date,p.payment_method,p.note,b.id,b.bill_number,b.total_amount ORDER BY b.bill_number");
            }
            $stmt->execute(['receipt_id'=>$receipt['id']]); $receipt['allocations']=$stmt->fetchAll();
            if(!empty($receipt['deleted_by'])){
                $userQuery=$pdo->prepare('SELECT username FROM mt_users WHERE id=:id LIMIT 1');
                $userQuery->execute(['id'=>(int)$receipt['deleted_by']]);
                $receipt['deleted_by_name']=$userQuery->fetchColumn()?:'Unknown user';
            }
            jsonResponse(['success'=>true,'receipt'=>$receipt]);
        }

        if ($action === 'save_bill_status' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            $billId = (int)($_POST['bill_id'] ?? 0);
            $status = trim((string)($_POST['status_code'] ?? ''));
            $paymentInput = trim((string)($_POST['payment_amount'] ?? ''));
            $paymentDateInput = trim((string)($_POST['payment_date'] ?? ''));
            $paymentNote = trim((string)($_POST['payment_note'] ?? ''));
            $issueReason = trim((string)($_POST['issue_reason'] ?? ''));
            $statusNote = trim((string)($_POST['status_note'] ?? ''));
            $settleShort = (string)($_POST['settle_short'] ?? '') === '1';
            $validStatuses = ['Due', 'Partially Paid', 'Paid', 'Issue'];
            if ($billId < 1 || !in_array($status, $validStatuses, true)) jsonResponse(['success' => false, 'message' => 'Choose a valid bill status.'], 422);
            if ($paymentInput !== '' && (!is_numeric($paymentInput) || (float)$paymentInput <= 0
                || abs((float)$paymentInput * 100 - round((float)$paymentInput * 100)) > 1e-7)) {
                jsonResponse(['success' => false, 'message' => 'Enter a payment amount greater than zero with up to two decimal places.'], 422);
            }
            $paymentAmount = $paymentInput === '' ? 0.0 : round((float)$paymentInput, 2);
            if ($paymentAmount > 0) jsonResponse(['success' => false, 'message' => 'Use the Payment action to record money so a money receipt is created.'], 422);
            $paymentDate = null;
            if ($paymentAmount > 0) {
                $paymentDate = DateTime::createFromFormat('Y-m-d', $paymentDateInput);
                if (!$paymentDate || $paymentDate->format('Y-m-d') !== $paymentDateInput) jsonResponse(['success' => false, 'message' => 'Choose the date this payment was received.'], 422);
            }
            if ($status === 'Issue' && $issueReason === '') jsonResponse(['success' => false, 'message' => 'Enter the reason for this issue.'], 422);
            if ($settleShort && $status !== 'Paid') jsonResponse(['success' => false, 'message' => 'Choose Paid to settle a bill for less than its full amount.'], 422);

            $pdo->beginTransaction();
            $exists = $pdo->prepare("SELECT b.id,b.total_amount,(SELECT status_code FROM mt_bill_status_updates WHERE bill_id=b.id ORDER BY id DESC LIMIT 1) AS status_code FROM mt_bills b WHERE b.id=:id AND " . recordEditWhere('b') . " LIMIT 1 FOR UPDATE");
            $exists->execute(['id' => $billId]);
            $billRecord = $exists->fetch();
            if (!$billRecord) {
                $pdo->rollBack();
                jsonResponse(['success' => false, 'message' => 'Bill not found.'], 404);
            }
            if (($billRecord['status_code'] ?? '') === 'Deleted') {
                $pdo->rollBack();
                jsonResponse(['success' => false, 'message' => 'This bill is marked as Deleted and cannot be updated.'], 422);
            }
            $billAmount = (float)$billRecord['total_amount'];
            $sumQuery = $pdo->prepare('SELECT COALESCE(SUM(payment_amount),0) FROM mt_bill_payments WHERE bill_id=:id');
            $sumQuery->execute(['id' => $billId]);
            $receivedAmount = (float)$sumQuery->fetchColumn() + $paymentAmount;
            $shortSettlement = $settleShort && $receivedAmount > 0 && $receivedAmount + 0.001 < $billAmount;
            if ($status === 'Paid' && $billAmount > 0 && $receivedAmount + 0.001 < $billAmount && !$shortSettlement) {
                $pdo->rollBack();
                jsonResponse(['success' => false, 'message' => 'To mark this bill Paid below its full amount, select the short-settlement option.'], 422);
            }
            if ($settleShort && !$shortSettlement) {
                $pdo->rollBack();
                jsonResponse(['success' => false, 'message' => 'Short settlement requires a received amount below the full bill amount.'], 422);
            }

            if ($paymentAmount > 0) {
                $payment = $pdo->prepare('INSERT INTO mt_bill_payments (bill_id,payment_amount,payment_date,note) VALUES (:bill_id,:amount,:payment_date,:note)');
                $payment->execute([
                    'bill_id' => $billId,
                    'amount' => number_format($paymentAmount, 2, '.', ''),
                    'payment_date' => $paymentDate->format('Y-m-d 00:00:00'),
                    'note' => $paymentNote !== '' ? $paymentNote : null,
                ]);
            }
            $savedStatus = $status === 'Issue' ? 'Issue'
                : ($shortSettlement || ($billAmount > 0 && $receivedAmount + 0.001 >= $billAmount) ? 'Paid'
                    : ($receivedAmount > 0 ? 'Partially Paid' : 'Due'));
            $savedNote = $savedStatus === 'Issue' ? $issueReason : $statusNote;
            $statusInsert = $pdo->prepare('INSERT INTO mt_bill_status_updates (bill_id,status_code,received_amount,settled_short,follow_up_at,note)
                VALUES (:bill_id,:status_code,:received_amount,:settled_short,NULL,:note)');
            $statusInsert->execute([
                'bill_id' => $billId,
                'status_code' => $savedStatus,
                'received_amount' => number_format($receivedAmount, 2, '.', ''),
                'settled_short' => $shortSettlement ? 1 : 0,
                'note' => $savedNote,
            ]);
            $pdo->commit();
            jsonResponse(['success' => true, 'message' => 'Payment and bill status saved.']);
        }

        if ($action === 'save_bill' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!appCan($pdo, 'task_orders', 'view')) jsonResponse(['success'=>false,'message'=>'Task Order view permission is required to create a bill.'],403);
            $billNumber = trim((string)($_POST['bill_number'] ?? ''));
            $billSubject = trim((string)($_POST['subject'] ?? ''));
            $poNumber = trim((string)($_POST['po_number'] ?? ''));
            if(mb_strlen($poNumber,'UTF-8')>100)jsonResponse(['success'=>false,'message'=>'PO number must be 100 characters or fewer.'],422);
            if ($billNumber === '' || mb_strlen($billNumber, 'UTF-8') > 40) jsonResponse(['success'=>false,'message'=>'Enter a bill number (up to 40 characters).'],422);
            if ($billSubject === '' || mb_strlen($billSubject, 'UTF-8') > 255) jsonResponse(['success'=>false,'message'=>'Enter a bill subject (up to 255 characters).'],422);
            $taskOrderIds = array_values(array_unique(array_filter(array_map('intval', explode(',', (string)($_POST['task_order_ids'] ?? ''))))));
            $requestedItems = json_decode((string)($_POST['items_json'] ?? ''), true);
            if (!$taskOrderIds || !is_array($requestedItems)) jsonResponse(['success' => false, 'message' => 'Select task orders and bill quantities.'], 422);
            $placeholders = implode(',', array_fill(0, count($taskOrderIds), '?'));
            $pdo->beginTransaction();
            $stmt = $pdo->prepare("SELECT task_order.id, task_order.client_id, c.company_id FROM mt_task_orders task_order INNER JOIN customers c ON c.id=task_order.client_id WHERE " . recordOwnerWhere('task_order') . " AND task_order.id IN ($placeholders) FOR UPDATE");
            $stmt->execute($taskOrderIds);
            $orders = $stmt->fetchAll();
            $companyIds = array_values(array_unique(array_map('intval', array_column($orders, 'company_id'))));
            if (count($orders) !== count($taskOrderIds) || count($companyIds) !== 1 || $companyIds[0] < 1) {
                $pdo->rollBack();
                jsonResponse(['success' => false, 'message' => 'The selected task orders must exist and belong to one company.'], 422);
            }
            $clientByPo = [];
            foreach ($orders as $order) $clientByPo[(int)$order['id']] = (int)$order['client_id'];
            $billClientId = $clientByPo[(int)$taskOrderIds[0]] ?? 0;
            if ($billClientId < 1) {
                $pdo->rollBack();
                jsonResponse(['success'=>false,'message'=>'The selected task orders do not have a linked client.'],422);
            }
            $stmt = $pdo->prepare("SELECT id FROM mt_task_order_items WHERE task_order_id IN ($placeholders) FOR UPDATE");
            $stmt->execute($taskOrderIds);
            $stmt = $pdo->prepare("SELECT poi.id, poi.task_order_id, poi.serial_no, poi.item_name, poi.item_description, poi.size_text,
                    poi.quantity AS ordered_quantity, poi.unit, poi.total_units, poi.unit_rate,
                    COALESCE(billed.quantity,0) AS billed_quantity
                FROM mt_task_order_items poi
                LEFT JOIN (SELECT task_order_item_id, SUM(quantity) AS quantity FROM mt_bill_items GROUP BY task_order_item_id) billed
                    ON billed.task_order_item_id=poi.id
                WHERE poi.task_order_id IN ($placeholders)");
            $stmt->execute($taskOrderIds);
            $sourceItems = [];
            foreach ($stmt->fetchAll() as $item) $sourceItems[(int)$item['id']] = $item;
            $billLines = [];
            $seenItemIds = [];
            $billTotal = 0.0;
            foreach ($requestedItems as $requested) {
                if (!empty($requested['manual'])) {
                    $orderId=(int)($requested['task_order_id']??0);$name=trim((string)($requested['item_name']??''));$description=trim((string)($requested['item_description']??''));$size=trim((string)($requested['size_text']??''));$unit=trim((string)($requested['unit']??''));$quantity=$requested['quantity']??null;$units=$requested['total_units']??null;$requestedRate=$requested['unit_rate']??null;
                    if(!isset($clientByPo[$orderId])||$name===''||$unit===''||!is_numeric($quantity)||(float)$quantity<=0||abs((float)$quantity*100-round((float)$quantity*100))>1e-7||!is_numeric($units)||(float)$units<=0||!is_numeric($requestedRate)||(float)$requestedRate<0||abs((float)$requestedRate*100-round((float)$requestedRate*100))>1e-7){$pdo->rollBack();jsonResponse(['success'=>false,'message'=>'A manual item needs a selected Task Order, item name, unit, valid quantity, total units, and unit rate.'],422);}
                    $rate=round((float)$requestedRate,2);$lineTotal=round((float)$units*$rate,2);$billLines[]=['task_order_id'=>$orderId,'task_order_item_id'=>null,'serial_no'=>count($billLines)+1,'item_name'=>$name,'item_description'=>$description?:null,'size_text'=>$size?:null,'quantity'=>round((float)$quantity,2),'unit'=>$unit,'total_units'=>round((float)$units,3),'unit_rate'=>$rate,'line_total'=>$lineTotal];$billTotal+=$lineTotal;continue;
                }
                $itemId = (int)($requested['task_order_item_id'] ?? 0);
                $quantity = $requested['quantity'] ?? null;
                $requestedRate = $requested['unit_rate'] ?? null;
                if ($itemId < 1 || !is_numeric($quantity) || (float)$quantity <= 0
                    || abs((float)$quantity * 100 - round((float)$quantity * 100)) > 1e-7
                    || !is_numeric($requestedRate) || (float)$requestedRate < 0
                    || abs((float)$requestedRate * 100 - round((float)$requestedRate * 100)) > 1e-7
                    || isset($seenItemIds[$itemId])) {
                    $pdo->rollBack();
                    jsonResponse(['success' => false, 'message' => 'Enter a positive quantity and a valid unit rate with no more than two decimal places.'], 422);
                }
                $source = $sourceItems[$itemId] ?? null;
                if (!$source) {
                    $pdo->rollBack();
                    jsonResponse(['success' => false, 'message' => 'A billed item does not belong to the selected task orders.'], 422);
                }
                $remaining = (float)$source['ordered_quantity'] - (float)$source['billed_quantity'];
                if ((float)$quantity > $remaining) {
                    $pdo->rollBack();
                    jsonResponse(['success' => false, 'message' => 'A billed quantity is greater than the remaining quantity on its task order.'], 422);
                }
                $orderedQuantity = (float)$source['ordered_quantity'];
                $unitsPerQuantity = $orderedQuantity > 0 ? (float)$source['total_units'] / $orderedQuantity : 0;
                $billedUnits = round($unitsPerQuantity * (float)$quantity, 3);
                $rate = round((float)$requestedRate, 2);
                $lineTotal = round($billedUnits * $rate, 2);
                $billLines[] = [
                    'task_order_id' => (int)$source['task_order_id'],
                    'task_order_item_id' => $itemId,
                    'serial_no' => count($billLines) + 1,
                    'item_name' => $source['item_name'],
                    'item_description' => $source['item_description'],
                    'size_text' => $source['size_text'],
                    'quantity' => round((float)$quantity, 2),
                    'unit' => $source['unit'],
                    'total_units' => $billedUnits,
                    'unit_rate' => $rate,
                    'line_total' => $lineTotal,
                ];
                $billTotal += $lineTotal;
                $seenItemIds[$itemId] = true;
            }
            if (!$billLines) {
                $pdo->rollBack();
                jsonResponse(['success' => false, 'message' => 'Add at least one item quantity to this bill.'], 422);
            }
            $duplicate = $pdo->prepare('SELECT id FROM mt_bills WHERE company_id=:company_id AND bill_number=:bill_number LIMIT 1 FOR UPDATE');
            $duplicate->execute(['company_id'=>$companyIds[0], 'bill_number'=>$billNumber]);
            if ($duplicate->fetchColumn()) {
                $pdo->rollBack();
                jsonResponse(['success'=>false,'message'=>'This bill number is already used by this company. Choose a different bill number.'],409);
            }
            $stmt = $pdo->prepare('INSERT INTO mt_bills (bill_number,po_number,subject,company_id,client_id,total_amount,created_by) VALUES (:bill_number,:po_number,:subject,:company_id,:client_id,:total_amount,:created_by)');
            $stmt->execute(['bill_number'=>$billNumber, 'po_number'=>$poNumber!==''?$poNumber:null, 'subject'=>$billSubject, 'company_id' => $companyIds[0], 'client_id'=>$billClientId, 'total_amount' => number_format($billTotal, 2, '.', ''), 'created_by' => currentOwnerId()]);
            $billId = (int)$pdo->lastInsertId();
            $referenceNumber = '#' . str_pad((string)$billId, 4, '0', STR_PAD_LEFT);
            $stmt = $pdo->prepare('UPDATE mt_bills SET reference_number=:reference_number WHERE id=:id');
            $stmt->execute(['reference_number' => $referenceNumber, 'id' => $billId]);
            $insert = $pdo->prepare('INSERT INTO mt_bill_items
                (bill_id,task_order_id,task_order_item_id,serial_no,item_name,item_description,size_text,quantity,unit,total_units,unit_rate,line_total)
                VALUES (:bill_id,:task_order_id,:task_order_item_id,:serial_no,:item_name,:item_description,:size_text,:quantity,:unit,:total_units,:unit_rate,:line_total)');
            foreach ($billLines as $line) $insert->execute(['bill_id' => $billId] + $line);
            $pdo->commit();
            jsonResponse(['success' => true, 'message' => 'Bill saved.', 'id' => $billId]);
        }

        if ($action === 'delete_bill' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            $stmt = $pdo->prepare('DELETE FROM mt_bills WHERE id=:id AND ' . recordOwnerOnlyWhere('mt_bills'));
            $stmt->execute(['id' => (int)($_POST['id'] ?? 0)]);
            jsonResponse(['success' => true, 'message' => 'Bill deleted.']);
        }

        if ($action === 'get_requisition_task_orders') {
            if(!appCan($pdo,'task_orders','view'))jsonResponse(['success'=>false,'message'=>'Task Order view permission is required.'],403);
            $stmt=$pdo->query("SELECT task_order.id,task_order.to_number,task_order.project_name,task_order.created_at,c.customer_name,co.id AS company_id,co.company_name,
                    (SELECT COUNT(*) FROM mt_task_order_items poi WHERE poi.task_order_id=task_order.id) AS item_count
                FROM mt_task_orders task_order LEFT JOIN customers c ON c.id=task_order.client_id LEFT JOIN companies co ON co.id=c.company_id
                WHERE ".recordOwnerWhere('task_order')." ORDER BY task_order.created_at DESC,task_order.id DESC");
            jsonResponse(['success'=>true,'task_orders'=>$stmt->fetchAll()]);
        }

        if ($action === 'get_requisition_task_order_data') {
            if(!appCan($pdo,'task_orders','view'))jsonResponse(['success'=>false,'message'=>'Task Order view permission is required.'],403);
            $taskOrderId=(int)($_GET['task_order_id']??0);
            $stmt=$pdo->prepare('SELECT task_order.id,task_order.to_number,task_order.project_name,c.customer_name,co.company_name FROM mt_task_orders task_order LEFT JOIN customers c ON c.id=task_order.client_id LEFT JOIN companies co ON co.id=c.company_id WHERE task_order.id=:id AND '.recordOwnerWhere('task_order').' LIMIT 1');
            $stmt->execute(['id'=>$taskOrderId]);$taskOrder=$stmt->fetch();if(!$taskOrder)jsonResponse(['success'=>false,'message'=>'Task Order not found.'],404);
            $stmt=$pdo->prepare('SELECT id,serial_no,item_name,item_description,size_text,quantity,unit,total_units FROM mt_task_order_items WHERE task_order_id=:id ORDER BY serial_no,id');
            $stmt->execute(['id'=>$taskOrderId]);jsonResponse(['success'=>true,'task_order'=>$taskOrder,'items'=>$stmt->fetchAll()]);
        }

        if ($action === 'save_requisition' && $_SERVER['REQUEST_METHOD']==='POST') {
            if(!appCan($pdo,'task_orders','view'))jsonResponse(['success'=>false,'message'=>'Task Order view permission is required.'],403);
            $taskOrderId=(int)($_POST['task_order_id']??0);$scope=(string)($_POST['reference_scope']??'all_items');$note=trim((string)($_POST['note']??''));
            $selectedIds=json_decode((string)($_POST['task_order_item_ids_json']??'[]'),true);$inputLines=json_decode((string)($_POST['lines_json']??''),true);
            if($taskOrderId<1||!in_array($scope,['all_items','selected_items'],true)||!is_array($selectedIds)||!is_array($inputLines)||!$inputLines||count($inputLines)>200||mb_strlen($note)>4000)jsonResponse(['success'=>false,'message'=>'Choose a Task Order, reference scope, and at least one valid cost line.'],422);
            $orderQuery=$pdo->prepare('SELECT task_order.id,task_order.to_number,task_order.project_name FROM mt_task_orders task_order WHERE task_order.id=:id AND '.recordOwnerWhere('task_order').' LIMIT 1');$orderQuery->execute(['id'=>$taskOrderId]);$taskOrder=$orderQuery->fetch();if(!$taskOrder)jsonResponse(['success'=>false,'message'=>'Task Order not found or unavailable.'],404);
            $itemQuery=$pdo->prepare('SELECT id,serial_no,item_name,item_description,size_text,quantity,unit FROM mt_task_order_items WHERE task_order_id=:id ORDER BY serial_no,id');$itemQuery->execute(['id'=>$taskOrderId]);$availableItems=$itemQuery->fetchAll();$availableById=[];foreach($availableItems as $availableItem)$availableById[(int)$availableItem['id']]=$availableItem;$availableIds=array_keys($availableById);
            $selectedIds=array_values(array_unique(array_filter(array_map('intval',$selectedIds),static fn(int $id):bool=>$id>0)));
            if($scope==='all_items')$referenceIds=$availableIds;
            else{$referenceIds=$selectedIds;if(!$referenceIds||array_diff($referenceIds,$availableIds))jsonResponse(['success'=>false,'message'=>'Select one or more valid Task Order items for this requisition.'],422);}
            $cleanLines=[];$grandTotal=0.0;$fixedUnits=['Sft','Pcs','Job','Rft'];$seenClientLines=[];
            foreach($inputLines as $index=>$line){
                if(!is_array($line))jsonResponse(['success'=>false,'message'=>'Check each requisition cost line.'],422);
                $clientLineId=trim((string)($line['client_line_id']??''));if($clientLineId!==''&&isset($seenClientLines[$clientLineId]))continue;if($clientLineId!=='')$seenClientLines[$clientLineId]=true;
                $name=trim((string)($line['item_name']??''));$description=trim((string)($line['description']??''));$sizeText=trim((string)($line['size_text']??''));
                $quantityInput=trim((string)($line['quantity']??''));$priceInput=trim((string)($line['unit_price']??''));$rawUnit=trim((string)($line['unit']??''));
                $unit=$rawUnit==='Other'?trim((string)($line['other_unit']??'')):$rawUnit;
                if($name===''||mb_strlen($name)>190||mb_strlen($description)>4000||mb_strlen($sizeText)>100||!is_numeric($quantityInput)||!is_numeric($priceInput)||$rawUnit===''||$unit===''||mb_strlen($unit)>60||!in_array($rawUnit,$fixedUnits,true)&&$rawUnit!=='Other'||(float)$quantityInput<=0||(float)$quantityInput>1000000000||(float)$priceInput<0||(float)$priceInput>1000000000||abs((float)$quantityInput*1000-round((float)$quantityInput*1000))>1e-7||abs((float)$priceInput*100-round((float)$priceInput*100))>1e-7)jsonResponse(['success'=>false,'message'=>'Enter a valid name, quantity, unit, and unit price for every requisition line.'],422);
                $quantity=(float)$quantityInput;$totalUnits=$quantity;if(isSquareFootUnit($unit)){$area=sizeToSquareFeet($sizeText);if($area===null||$area<=0)jsonResponse(['success'=>false,'message'=>'Enter a valid size or area for every Sft item.'],422);$totalUnits=round($area*$quantity,3);}if($totalUnits<=0||$totalUnits>999999999.999)jsonResponse(['success'=>false,'message'=>'The calculated total units are outside the allowed range.'],422);
                $lineTotal=round($totalUnits*(float)$priceInput,2);$grandTotal+=$lineTotal;
            $selectedMaterialId=(int)($line['material_id']??0);$cleanLines[]=['serial_no'=>$index+1,'selected_material_id'=>$selectedMaterialId,'item_name'=>$name,'description'=>$description?:null,'size_text'=>$sizeText?:null,'quantity'=>number_format($quantity,3,'.',''),'total_units'=>number_format($totalUnits,3,'.',''),'unit'=>$unit,'unit_price'=>number_format((float)$priceInput,2,'.',''),'line_total'=>number_format($lineTotal,2,'.','')];
            }
            $cleanLines=mergeDuplicateRequisitionLines($cleanLines);$grandTotal=array_sum(array_map(static fn(array $line):float=>(float)$line['line_total'],$cleanLines));
            if($grandTotal>999999999999.99)jsonResponse(['success'=>false,'message'=>'The requisition total is too large.'],422);
            $pdo->beginTransaction();
            $insert=$pdo->prepare('INSERT INTO mt_requisitions (task_order_id,reference_scope,note,total_amount,created_by) VALUES (:task_order_id,:scope,:note,:total,:created_by)');
            $insert->execute(['task_order_id'=>$taskOrderId,'scope'=>$scope,'note'=>$note?:null,'total'=>number_format($grandTotal,2,'.',''),'created_by'=>currentOwnerId()]);$requisitionId=(int)$pdo->lastInsertId();
            $requisitionNumber='REQ-'.str_pad((string)$requisitionId,4,'0',STR_PAD_LEFT);$pdo->prepare('UPDATE mt_requisitions SET requisition_number=:number WHERE id=:id')->execute(['number'=>$requisitionNumber,'id'=>$requisitionId]);
            $referenceInsert=$pdo->prepare('INSERT INTO mt_requisition_task_order_items (requisition_id,task_order_item_id,item_serial_no,item_name_snapshot,item_description_snapshot,size_text_snapshot,quantity_snapshot,unit_snapshot) VALUES (:requisition_id,:item_id,:serial_no,:item_name,:item_description,:size_text,:quantity,:unit)');foreach($referenceIds as $referenceId){$item=$availableById[$referenceId];$referenceInsert->execute(['requisition_id'=>$requisitionId,'item_id'=>$referenceId,'serial_no'=>$item['serial_no'],'item_name'=>$item['item_name'],'item_description'=>$item['item_description'],'size_text'=>$item['size_text'],'quantity'=>$item['quantity'],'unit'=>$item['unit']]);}
            $lineInsert=$pdo->prepare('INSERT INTO mt_requisition_lines (requisition_id,material_id,serial_no,item_name,description,size_text,quantity,total_units,unit,unit_price,line_total) VALUES (:requisition_id,:material_id,:serial_no,:item_name,:description,:size_text,:quantity,:total_units,:unit,:unit_price,:line_total)');
            foreach($cleanLines as $line){$line['material_id']=saveRequisitionMaterialRate($pdo,$line,(int)$line['selected_material_id'],$requisitionId,$requisitionNumber);unset($line['selected_material_id']);$lineInsert->execute(['requisition_id'=>$requisitionId]+$line);}
            $pdo->commit();jsonResponse(['success'=>true,'id'=>$requisitionId,'requisition_id'=>$requisitionId,'requisition_number'=>$requisitionNumber,'message'=>'Requisition saved.']);
        }

        if ($action === 'update_requisition' && $_SERVER['REQUEST_METHOD']==='POST') {
            $id=(int)($_POST['id']??0);
            if(!canEditAppRecord($pdo,'requisitions',$id))jsonResponse(['success'=>false,'message'=>'You do not have edit access to this requisition.'],403);
            $existing=$pdo->prepare('SELECT id,task_order_id,requisition_number FROM mt_requisitions WHERE id=:id AND '.recordOwnerWhere('mt_requisitions').' LIMIT 1');$existing->execute(['id'=>$id]);$req=$existing->fetch();if(!$req)jsonResponse(['success'=>false,'message'=>'Requisition not found.'],404);
            $taskOrderId=(int)$req['task_order_id'];$scope=(string)($_POST['reference_scope']??'all_items');$note=trim((string)($_POST['note']??''));$selectedIds=json_decode((string)($_POST['task_order_item_ids_json']??'[]'),true);$inputLines=json_decode((string)($_POST['lines_json']??''),true);
            if(!in_array($scope,['all_items','selected_items'],true)||!is_array($selectedIds)||!is_array($inputLines)||!$inputLines||count($inputLines)>200||mb_strlen($note)>4000)jsonResponse(['success'=>false,'message'=>'Choose a reference scope and at least one valid cost line.'],422);
            $itemQuery=$pdo->prepare('SELECT id,serial_no,item_name,item_description,size_text,quantity,unit FROM mt_task_order_items WHERE task_order_id=:id ORDER BY serial_no,id');$itemQuery->execute(['id'=>$taskOrderId]);$availableItems=$itemQuery->fetchAll();$availableById=[];foreach($availableItems as $item)$availableById[(int)$item['id']]=$item;$availableIds=array_keys($availableById);$selectedIds=array_values(array_unique(array_filter(array_map('intval',$selectedIds),static fn(int $itemId):bool=>$itemId>0)));
            if($scope==='all_items')$referenceIds=$availableIds;else{$referenceIds=$selectedIds;if(!$referenceIds||array_diff($referenceIds,$availableIds))jsonResponse(['success'=>false,'message'=>'Select one or more valid Task Order items.'],422);}
            $clean=[];$total=0.0;$allowedUnits=['Sft','Pcs','Job','Rft'];foreach($inputLines as $i=>$line){if(!is_array($line))jsonResponse(['success'=>false,'message'=>'Check each requisition item.'],422);$name=trim((string)($line['item_name']??''));$description=trim((string)($line['description']??''));$size=trim((string)($line['size_text']??''));$qty=trim((string)($line['quantity']??''));$rawUnit=trim((string)($line['unit']??''));$unit=$rawUnit==='Other'?trim((string)($line['other_unit']??'')):$rawUnit;$price=trim((string)($line['unit_price']??''));if($name===''||mb_strlen($name)>190||mb_strlen($description)>4000||mb_strlen($size)>100||!is_numeric($qty)||!is_numeric($price)||!in_array($rawUnit,$allowedUnits,true)&&$rawUnit!=='Other'||$unit===''||mb_strlen($unit)>60||(float)$qty<=0||(float)$qty>1000000000||(float)$price<0||(float)$price>1000000000||abs((float)$qty*1000-round((float)$qty*1000))>1e-7||abs((float)$price*100-round((float)$price*100))>1e-7)jsonResponse(['success'=>false,'message'=>'Enter valid name, quantity, unit and unit price for every line.'],422);$units=(float)$qty;if(isSquareFootUnit($unit)){$area=sizeToSquareFeet($size);if($area===null||$area<=0)jsonResponse(['success'=>false,'message'=>'Enter a valid size for each Sft item.'],422);$units=round($area*(float)$qty,3);}if($units<=0||$units>999999999.999)jsonResponse(['success'=>false,'message'=>'Calculated units are outside the allowed range.'],422);$amount=round($units*(float)$price,2);$total+=$amount;$materialId=(int)($line['material_id']??0);$check=$pdo->prepare('SELECT id FROM mt_requisition_materials WHERE id=:id AND created_by=:owner');$check->execute(['id'=>$materialId,'owner'=>currentOwnerId()]);if(!$check->fetchColumn())$materialId=0;$clean[]=['material_id'=>$materialId?:null,'serial_no'=>$i+1,'item_name'=>$name,'description'=>$description?:null,'size_text'=>$size?:null,'quantity'=>number_format((float)$qty,3,'.',''),'total_units'=>number_format($units,3,'.',''),'unit'=>$unit,'unit_price'=>number_format((float)$price,2,'.',''),'line_total'=>number_format($amount,2,'.','')];}
            if($total>999999999999.99)jsonResponse(['success'=>false,'message'=>'The requisition total is too large.'],422);
            $pdo->beginTransaction();try{$pdo->prepare('UPDATE mt_requisitions SET reference_scope=:scope,note=:note,total_amount=:total WHERE id=:id')->execute(['scope'=>$scope,'note'=>$note?:null,'total'=>number_format($total,2,'.',''),'id'=>$id]);$pdo->prepare('DELETE FROM mt_requisition_lines WHERE requisition_id=:id')->execute(['id'=>$id]);$pdo->prepare('DELETE FROM mt_requisition_task_order_items WHERE requisition_id=:id')->execute(['id'=>$id]);$refInsert=$pdo->prepare('INSERT INTO mt_requisition_task_order_items (requisition_id,task_order_item_id,item_serial_no,item_name_snapshot,item_description_snapshot,size_text_snapshot,quantity_snapshot,unit_snapshot) VALUES (:req,:item,:serial,:name,:description,:size,:quantity,:unit)');foreach($referenceIds as $referenceId){$item=$availableById[$referenceId];$refInsert->execute(['req'=>$id,'item'=>$referenceId,'serial'=>$item['serial_no'],'name'=>$item['item_name'],'description'=>$item['item_description'],'size'=>$item['size_text'],'quantity'=>$item['quantity'],'unit'=>$item['unit']]);}$lineInsert=$pdo->prepare('INSERT INTO mt_requisition_lines (requisition_id,material_id,serial_no,item_name,description,size_text,quantity,total_units,unit,unit_price,line_total) VALUES (:req,:material,:serial,:name,:description,:size,:quantity,:units,:unit,:price,:amount)');foreach($clean as $line){$line['material_id']=saveRequisitionMaterialRate($pdo,$line,(int)($line['material_id']??0),$id,(string)$req['requisition_number']);$lineInsert->execute(['req'=>$id]+['material'=>$line['material_id'],'serial'=>$line['serial_no'],'name'=>$line['item_name'],'description'=>$line['description'],'size'=>$line['size_text'],'quantity'=>$line['quantity'],'units'=>$line['total_units'],'unit'=>$line['unit'],'price'=>$line['unit_price'],'amount'=>$line['line_total']]);}$pdo->commit();}catch(Throwable $error){if($pdo->inTransaction())$pdo->rollBack();throw $error;}
            jsonResponse(['success'=>true,'id'=>$id,'message'=>'Requisition updated.']);
        }

        if ($action === 'delete_requisition' && $_SERVER['REQUEST_METHOD']==='POST') {
            $id=(int)($_POST['id']??0);if(!canDeleteAppRecord($pdo,'requisitions',$id))jsonResponse(['success'=>false,'message'=>'You do not have delete access to this requisition.'],403);$pdo->beginTransaction();try{$stmt=$pdo->prepare('DELETE FROM mt_requisitions WHERE id=:id AND '.recordOwnerOnlyWhere('mt_requisitions'));$stmt->execute(['id'=>$id]);if(!$stmt->rowCount())jsonResponse(['success'=>false,'message'=>'Requisition not found or unavailable.'],404);$pdo->commit();}catch(Throwable $error){if($pdo->inTransaction())$pdo->rollBack();throw $error;}jsonResponse(['success'=>true,'message'=>'Requisition and all its items deleted.']);
        }

        if ($action === 'list_requisitions') {
            $term=trim((string)($_GET['q']??''));$params=[];$search='';
            if($term!==''){$search=" AND (req.requisition_number LIKE :req_number OR task_order.to_number LIKE :to_number OR task_order.project_name LIKE :project OR c.customer_name LIKE :client OR COALESCE(co.company_name,'') LIKE :company)";$like='%'.$term.'%';$params=['req_number'=>$like,'to_number'=>$like,'project'=>$like,'client'=>$like,'company'=>$like];}
            $stmt=$pdo->prepare("SELECT req.id,req.requisition_number,req.reference_scope,req.total_amount,req.created_at,req.updated_at,task_order.id AS task_order_id,task_order.to_number,task_order.project_name,c.customer_name,co.company_name,".recordEditFlagSql('req','requisitions').','.recordDeleteFlagSql('req').",
                    (SELECT COUNT(*) FROM mt_requisition_lines line WHERE line.requisition_id=req.id) AS line_count
                FROM mt_requisitions req INNER JOIN mt_task_orders task_order ON task_order.id=req.task_order_id LEFT JOIN customers c ON c.id=task_order.client_id LEFT JOIN companies co ON co.id=c.company_id
                WHERE ".recordOwnerWhere('req').$search." ORDER BY req.created_at DESC,req.id DESC");
            $stmt->execute($params);jsonResponse(['success'=>true,'requisitions'=>$stmt->fetchAll()]);
        }
        if ($action === 'get_requisition') {
            $stmt=$pdo->prepare("SELECT req.*,task_order.to_number,task_order.project_name,c.customer_name,co.company_name,COALESCE((SELECT SUM(to_item.line_total) FROM mt_task_order_items to_item WHERE to_item.task_order_id=req.task_order_id),0) AS task_order_total,COALESCE((SELECT SUM(requisition.total_amount) FROM mt_requisitions requisition WHERE requisition.task_order_id=req.task_order_id AND (requisition.created_at<req.created_at OR (requisition.created_at=req.created_at AND requisition.id<req.id)) AND ".recordOwnerWhere('requisition')."),0) AS previous_requisition_total,".recordEditFlagSql('req','requisitions').','.recordDeleteFlagSql('req')."
                FROM mt_requisitions req INNER JOIN mt_task_orders task_order ON task_order.id=req.task_order_id LEFT JOIN customers c ON c.id=task_order.client_id LEFT JOIN companies co ON co.id=c.company_id
                WHERE req.id=:id AND ".recordOwnerWhere('req').' LIMIT 1');
            $stmt->execute(['id'=>(int)($_GET['id']??0)]);$requisition=$stmt->fetch();if(!$requisition)jsonResponse(['success'=>false,'message'=>'Requisition not found.'],404);
            $stmt=$pdo->prepare('SELECT ref.task_order_item_id,COALESCE(ref.item_serial_no,poi.serial_no) AS serial_no,COALESCE(ref.item_name_snapshot,poi.item_name) AS item_name,COALESCE(ref.item_description_snapshot,poi.item_description) AS item_description,COALESCE(ref.size_text_snapshot,poi.size_text) AS size_text,COALESCE(ref.quantity_snapshot,poi.quantity) AS quantity,COALESCE(ref.unit_snapshot,poi.unit) AS unit FROM mt_requisition_task_order_items ref INNER JOIN mt_task_order_items poi ON poi.id=ref.task_order_item_id WHERE ref.requisition_id=:id ORDER BY COALESCE(ref.item_serial_no,poi.serial_no),ref.task_order_item_id');$stmt->execute(['id'=>$requisition['id']]);$requisition['reference_items']=$stmt->fetchAll();
            $stmt=$pdo->prepare('SELECT line.*,poi.item_name AS reference_item_name,poi.item_description AS reference_item_description,poi.size_text AS reference_item_size FROM mt_requisition_lines line LEFT JOIN mt_task_order_items poi ON poi.id=line.task_order_item_id WHERE line.requisition_id=:id ORDER BY line.serial_no,line.id');$stmt->execute(['id'=>$requisition['id']]);$requisitionLines=$stmt->fetchAll();
            foreach($requisitionLines as &$line){if((float)$line['total_units']<=0){$units=(float)$line['quantity'];if(isSquareFootUnit((string)$line['unit'])){$area=sizeToSquareFeet((string)($line['size_text']??''));if($area!==null)$units=round($area*(float)$line['quantity'],3);}$line['total_units']=number_format($units,3,'.','');}if((float)$line['line_total']<=0)$line['line_total']=number_format((float)$line['total_units']*(float)$line['unit_price'],2,'.','');}
            unset($line);$requisition['lines']=$requisitionLines;$requisition['total_amount']=number_format(array_sum(array_map(static fn(array $line):float=>(float)$line['line_total'],$requisition['lines'])),2,'.','');
            jsonResponse(['success'=>true,'requisition'=>$requisition]);
        }

        if ($action === 'get_task_order_requisitions') {
            $taskOrderId=(int)($_GET['task_order_id']??0);$orderQuery=$pdo->prepare('SELECT task_order.id,task_order.to_number,task_order.project_name,c.customer_name,co.company_name FROM mt_task_orders task_order LEFT JOIN customers c ON c.id=task_order.client_id LEFT JOIN companies co ON co.id=c.company_id WHERE task_order.id=:id AND '.recordOwnerWhere('task_order').' LIMIT 1');$orderQuery->execute(['id'=>$taskOrderId]);$taskOrder=$orderQuery->fetch();if(!$taskOrder)jsonResponse(['success'=>false,'message'=>'Task Order not found or unavailable.'],404);
            $stmt=$pdo->prepare('SELECT req.id,req.requisition_number,req.reference_scope,req.note,req.total_amount,req.created_at,req.updated_at,'.recordEditFlagSql('req','requisitions').','.recordDeleteFlagSql('req').' FROM mt_requisitions req WHERE req.task_order_id=:id AND '.recordOwnerWhere('req').' ORDER BY req.created_at,req.id');$stmt->execute(['id'=>$taskOrderId]);$groups=$stmt->fetchAll();$lineQuery=$pdo->prepare('SELECT line.*,mat.id AS material_id FROM mt_requisition_lines line LEFT JOIN mt_requisition_materials mat ON mat.id=line.material_id WHERE line.requisition_id=:id ORDER BY line.serial_no,line.id');$refQuery=$pdo->prepare('SELECT ref.task_order_item_id,COALESCE(ref.item_serial_no,poi.serial_no) AS serial_no,COALESCE(ref.item_name_snapshot,poi.item_name) AS item_name,COALESCE(ref.item_description_snapshot,poi.item_description) AS item_description,COALESCE(ref.size_text_snapshot,poi.size_text) AS size_text,COALESCE(ref.quantity_snapshot,poi.quantity) AS quantity,COALESCE(ref.unit_snapshot,poi.unit) AS unit FROM mt_requisition_task_order_items ref LEFT JOIN mt_task_order_items poi ON poi.id=ref.task_order_item_id WHERE ref.requisition_id=:id ORDER BY COALESCE(ref.item_serial_no,poi.serial_no),ref.task_order_item_id');$grandTotal=0.0;
            foreach($groups as &$group){$lineQuery->execute(['id'=>$group['id']]);$group['lines']=$lineQuery->fetchAll();foreach($group['lines'] as &$line){if((float)$line['total_units']<=0){$units=(float)$line['quantity'];if(isSquareFootUnit((string)$line['unit'])){$area=sizeToSquareFeet((string)($line['size_text']??''));if($area!==null)$units=round($area*(float)$line['quantity'],3);}$line['total_units']=number_format($units,3,'.','');}if((float)$line['line_total']<=0)$line['line_total']=number_format((float)$line['total_units']*(float)$line['unit_price'],2,'.','');}$group['subtotal']=number_format(array_sum(array_map(static fn(array $line):float=>(float)$line['line_total'],$group['lines'])),2,'.','');$grandTotal+=(float)$group['subtotal'];$refQuery->execute(['id'=>$group['id']]);$group['reference_items']=$refQuery->fetchAll();}unset($group,$line);$taskOrder['requisitions']=$groups;$taskOrder['requisition_count']=count($groups);$taskOrder['requisition_grand_total']=number_format($grandTotal,2,'.','');jsonResponse(['success'=>true,'task_order'=>$taskOrder]);
        }

        if ($action === 'list_task_orders') {
            $term = trim((string)($_GET['q'] ?? ''));
            $statusFilter = (string)($_GET['status'] ?? 'active');
            if (!in_array($statusFilter, ['active', 'all', 'Pending', 'Partially billed', 'Fully billed'], true)) $statusFilter = 'active';
            $statusCondition = match ($statusFilter) {
                'all' => '1=1',
                'Pending' => 'COALESCE(billing.billed_quantity,0)<=0',
                'Partially billed' => 'COALESCE(billing.billed_quantity,0)>0 AND billing.billed_quantity<billing.ordered_quantity',
                'Fully billed' => 'COALESCE(billing.ordered_quantity,0)>0 AND billing.billed_quantity>=billing.ordered_quantity',
                default => '(COALESCE(billing.billed_quantity,0)<=0 OR billing.billed_quantity<billing.ordered_quantity)',
            };
            $stmt = $pdo->prepare('SELECT task_order.id, task_order.to_number, task_order.project_name, task_order.order_type, task_order.production_status, task_order.delivery_at, task_order.delivery_location, task_order.created_at, ' . recordEditFlagSql('task_order','task_orders') . ', ' . recordDeleteFlagSql('task_order') . ',
                    c.customer_name, co.id AS company_id, co.company_name,
                    (SELECT COUNT(*) FROM mt_task_order_items poi WHERE poi.task_order_id=task_order.id) AS item_count,
                    COALESCE(billing.ordered_quantity,0) AS total_quantity,
                    GREATEST(COALESCE(billing.ordered_quantity,0)-COALESCE(billing.billed_quantity,0),0) AS pending_quantity,
                    (SELECT COALESCE(SUM(poi.total_units),0) FROM mt_task_order_items poi WHERE poi.task_order_id=task_order.id) AS total_units,
                    (SELECT COALESCE(SUM(poi.line_total),0) FROM mt_task_order_items poi WHERE poi.task_order_id=task_order.id) AS grand_total,
                    COALESCE(requisition_cost.internal_cost,0) AS internal_cost,
                    COALESCE(billing.billed_quantity,0) AS billed_quantity,
                    COALESCE(billing.billed_amount,0) AS billed_amount,
                    COALESCE(billing.pending_amount,0) AS pending_amount,
                    CASE WHEN COALESCE(billing.billed_quantity,0)<=0 THEN "Pending"
                         WHEN COALESCE(billing.billed_quantity,0)>=COALESCE(billing.ordered_quantity,0) THEN "Fully billed"
                         ELSE "Partially billed" END AS billing_status,
                    COALESCE(delivery.delivered_quantity,0) AS delivered_quantity,
                    CASE WHEN COALESCE(delivery.delivered_quantity,0)<=0 THEN "Delivery Pending"
                         WHEN COALESCE(delivery.delivered_quantity,0)>=COALESCE(billing.ordered_quantity,0) THEN "Fully Delivery"
                         ELSE "Partially Delivery" END AS delivery_status
                FROM mt_task_orders task_order INNER JOIN customers c ON c.id=task_order.client_id INNER JOIN companies co ON co.id=c.company_id
                LEFT JOIN (SELECT req.task_order_id,SUM(req.total_amount) AS internal_cost FROM mt_requisitions req WHERE ' . recordOwnerWhere('req') . ' GROUP BY req.task_order_id) requisition_cost ON requisition_cost.task_order_id=task_order.id
                LEFT JOIN (
                    SELECT poi.task_order_id, SUM(poi.quantity) AS ordered_quantity,
                        SUM(COALESCE(billed.quantity,0)) AS billed_quantity,
                        SUM(ROUND(CASE WHEN poi.quantity>0 THEN COALESCE(billed.quantity,0)*(poi.line_total/poi.quantity) ELSE 0 END,2)) AS billed_amount,
                        SUM(GREATEST(ROUND(poi.line_total-CASE WHEN poi.quantity>0 THEN COALESCE(billed.quantity,0)*(poi.line_total/poi.quantity) ELSE 0 END,2),0)) AS pending_amount
                    FROM mt_task_order_items poi
                    LEFT JOIN (SELECT task_order_item_id, SUM(quantity) AS quantity FROM mt_bill_items GROUP BY task_order_item_id) billed
                        ON billed.task_order_item_id=poi.id
                    GROUP BY poi.task_order_id
                ) billing ON billing.task_order_id=task_order.id
                LEFT JOIN (
                    SELECT source_order_item.task_order_id,
                        SUM(CASE WHEN challan.received=1 THEN COALESCE(challan_item.received_quantity,0) ELSE 0 END) AS delivered_quantity
                    FROM mt_delivery_challan_items challan_item
                    INNER JOIN mt_delivery_challans challan ON challan.id=challan_item.challan_id
                    INNER JOIN mt_task_order_items source_order_item ON source_order_item.id=challan_item.task_order_item_id
                    GROUP BY source_order_item.task_order_id
                ) delivery ON delivery.task_order_id=task_order.id
                WHERE ' . recordOwnerWhere('task_order') . ' AND (task_order.to_number LIKE :to_term OR task_order.project_name LIKE :project_term OR c.customer_name LIKE :client_term OR co.company_name LIKE :company_term)
                    AND ' . $statusCondition . '
                ORDER BY task_order.created_at DESC, task_order.id DESC');
            $likeTerm = '%' . $term . '%';
            $stmt->execute(['to_term' => $likeTerm, 'project_term' => $likeTerm, 'client_term' => $likeTerm, 'company_term' => $likeTerm]);
            jsonResponse(['success' => true, 'task_orders' => $stmt->fetchAll()]);
        }

        if ($action === 'get_task_order') {
            $stmt = $pdo->prepare('SELECT task_order.*, c.customer_name, co.company_name, co.address AS client_address, ' . recordEditFlagSql('task_order','task_orders') . ', ' . recordDeleteFlagSql('task_order') . ' FROM mt_task_orders task_order
                INNER JOIN customers c ON c.id=task_order.client_id INNER JOIN companies co ON co.id=c.company_id WHERE task_order.id=:id AND ' . recordOwnerWhere('task_order') . ' LIMIT 1');
            $stmt->execute(['id' => (int)($_GET['id'] ?? 0)]);
            $order = $stmt->fetch();
            if (!$order) jsonResponse(['success' => false, 'message' => 'Task Order not found.'], 404);
            $order['department_ids'] = array_values(array_filter(array_map('intval', explode(',', (string)($order['department_ids'] ?? '')))));
            $deptStmt = $pdo->prepare('SELECT department_name FROM departments WHERE id IN (' . (count($order['department_ids']) ? implode(',', $order['department_ids']) : '0') . ') ORDER BY department_name');
            $deptStmt->execute(); $order['departments'] = array_column($deptStmt->fetchAll(), 'department_name');
            $stmt = $pdo->prepare("SELECT poi.id, poi.serial_no, poi.item_name, poi.item_description, poi.item_note, poi.size_text, poi.size_sqft,
                    poi.quantity, poi.unit, poi.total_units, poi.unit_rate, poi.line_total,
                    COALESCE(billed.quantity,0) AS billed_quantity,
                    COALESCE(billed.bill_references,'') AS bill_references,
                    COALESCE(challan.challan_references,'') AS challan_references,
                    GREATEST(poi.quantity-COALESCE(billed.quantity,0),0) AS pending_quantity
                FROM mt_task_order_items poi
                LEFT JOIN (SELECT bi.task_order_item_id, SUM(bi.quantity) AS quantity,
                        GROUP_CONCAT(CONCAT(b.bill_number,' (',TRIM(TRAILING '.' FROM TRIM(TRAILING '0' FROM CAST(bi.quantity AS CHAR))),')') ORDER BY b.id SEPARATOR ', ') AS bill_references
                    FROM mt_bill_items bi INNER JOIN mt_bills b ON b.id=bi.bill_id GROUP BY bi.task_order_item_id) billed
                    ON billed.task_order_item_id=poi.id
                LEFT JOIN (SELECT ci.task_order_item_id,
                        GROUP_CONCAT(DISTINCT CONCAT(dc.challan_number,' (',TRIM(TRAILING '.' FROM TRIM(TRAILING '0' FROM CAST(COALESCE(ci.received_quantity,ci.quantity) AS CHAR))),')') ORDER BY dc.id SEPARATOR ', ') AS challan_references
                    FROM mt_delivery_challan_items ci INNER JOIN mt_delivery_challans dc ON dc.id=ci.challan_id
                    WHERE ci.task_order_item_id IS NOT NULL GROUP BY ci.task_order_item_id) challan
                    ON challan.task_order_item_id=poi.id
                WHERE poi.task_order_id=:id ORDER BY poi.serial_no, poi.id");
            $stmt->execute(['id' => $order['id']]);
            $order['items'] = $stmt->fetchAll();
            $refStmt=$pdo->prepare('SELECT bi.task_order_item_id,b.id,b.bill_number FROM mt_bill_items bi INNER JOIN mt_bills b ON b.id=bi.bill_id WHERE bi.task_order_id=:id ORDER BY b.id');$refStmt->execute(['id'=>$order['id']]);$billRefs=[];foreach($refStmt->fetchAll() as $ref)$billRefs[(int)$ref['task_order_item_id']][]=['id'=>(int)$ref['id'],'number'=>$ref['bill_number']];
            $refStmt=$pdo->prepare('SELECT ci.task_order_item_id,dc.id,dc.challan_number FROM mt_delivery_challan_items ci INNER JOIN mt_delivery_challans dc ON dc.id=ci.challan_id WHERE ci.task_order_id=:id AND ci.task_order_item_id IS NOT NULL ORDER BY dc.id');$refStmt->execute(['id'=>$order['id']]);$challanRefs=[];foreach($refStmt->fetchAll() as $ref)$challanRefs[(int)$ref['task_order_item_id']][]=['id'=>(int)$ref['id'],'number'=>$ref['challan_number']];
            $challanList=$pdo->prepare('SELECT DISTINCT dc.id,dc.challan_number FROM mt_delivery_challans dc INNER JOIN mt_delivery_challan_items ci ON ci.challan_id=dc.id WHERE ci.task_order_id=:id ORDER BY dc.id');$challanList->execute(['id'=>$order['id']]);$order['delivery_challans']=$challanList->fetchAll();
            foreach($order['items'] as &$line){$line['bill_records']=$billRefs[(int)$line['id']]??[];$line['challan_records']=$challanRefs[(int)$line['id']]??[];}unset($line);
            $stmt = $pdo->prepare("SELECT DISTINCT b.id,b.bill_number,b.total_amount,b.created_at,co.company_name,
                    COALESCE(status.status_code,'Unpaid') AS status_code,
                    COALESCE(status.received_amount,0) AS received_amount,
                    status.follow_up_at,status.note AS status_note,status.created_at AS status_updated_at
                FROM mt_bill_items bi
                INNER JOIN mt_bills b ON b.id=bi.bill_id
                LEFT JOIN customers c ON c.id=b.client_id
                LEFT JOIN companies co ON co.id=COALESCE(b.company_id,c.company_id)
                LEFT JOIN (SELECT current_status.* FROM mt_bill_status_updates current_status
                    INNER JOIN (SELECT bill_id,MAX(id) AS latest_id FROM mt_bill_status_updates GROUP BY bill_id) latest
                        ON latest.latest_id=current_status.id) status ON status.bill_id=b.id
                WHERE bi.task_order_id=:id ORDER BY b.created_at DESC,b.id DESC");
            $stmt->execute(['id' => $order['id']]);
            $order['bills'] = $stmt->fetchAll();
            if ($order['bills']) {
                $billIds = array_map(static fn(array $bill): int => (int)$bill['id'], $order['bills']);
                $historyMarks = implode(',', array_fill(0, count($billIds), '?'));
                $historyQuery = $pdo->prepare("SELECT bill_id,id,status_code,received_amount,follow_up_at,note,created_at
                    FROM mt_bill_status_updates WHERE bill_id IN ($historyMarks) ORDER BY id DESC");
                $historyQuery->execute($billIds);
                $historyByBill = [];
                foreach ($historyQuery->fetchAll() as $entry) $historyByBill[(int)$entry['bill_id']][] = $entry;
                foreach ($order['bills'] as &$bill) $bill['status_history'] = $historyByBill[(int)$bill['id']] ?? [];
                unset($bill);
            }
            $requisitionSummary=$pdo->prepare('SELECT req.id,req.requisition_number,req.total_amount FROM mt_requisitions req WHERE req.task_order_id=:id AND '.recordOwnerWhere('req').' ORDER BY req.created_at,req.id');$requisitionSummary->execute(['id'=>$order['id']]);$order['requisition_references']=$requisitionSummary->fetchAll();$order['requisition_count']=count($order['requisition_references']);$order['requisition_grand_total']=number_format(array_sum(array_map(static fn(array $req):float=>(float)$req['total_amount'],$order['requisition_references'])),2,'.','');
            $order['requisition_lines']=[];
            if(appCan($pdo,'requisitions','view')){$requisitionLines=$pdo->prepare('SELECT req.id AS requisition_id,req.requisition_number,line.serial_no,line.item_name,line.quantity,line.unit,line.line_total FROM mt_requisition_lines line INNER JOIN mt_requisitions req ON req.id=line.requisition_id WHERE req.task_order_id=:id AND '.recordOwnerWhere('req').' ORDER BY req.created_at,req.id,line.serial_no,line.id');$requisitionLines->execute(['id'=>$order['id']]);$order['requisition_lines']=$requisitionLines->fetchAll();}
            jsonResponse(['success' => true, 'task_order' => $order]);
        }

        if ($action === 'save_task_order' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            $id = (int)($_POST['id'] ?? 0);
            $clientId = (int)($_POST['client_id'] ?? 0);
            $projectName = trim((string)($_POST['project_name'] ?? ''));
            $deliveryInput = trim((string)($_POST['delivery_at'] ?? ''));
            $deliveryAt = $deliveryInput !== '' ? str_replace('T', ' ', $deliveryInput) . (strlen($deliveryInput) === 16 ? ':00' : '') : null;
            $deliveryLocation = trim((string)($_POST['delivery_location'] ?? '')) ?: null;
            $taskOrderNumber = trim((string)($_POST['to_number'] ?? '')) ?: null;
            $orderType = trim((string)($_POST['order_type'] ?? 'Production Order')) ?: 'Production Order';
            $productionStatus = (string)($_POST['production_status'] ?? 'Open');
            if (!in_array($productionStatus, ['Open','In Progress','On Hold','Completed','Cancelled'], true)) $productionStatus='Open';
            if ($orderType === 'Others') $orderType = trim((string)($_POST['order_type_other'] ?? ''));
            $departmentIds = array_values(array_unique(array_filter(array_map('intval', (array)json_decode((string)($_POST['department_ids'] ?? '[]'), true)))));
            if ($orderType === '') jsonResponse(['success'=>false,'message'=>'Enter the custom order type.'],422);
            if ($departmentIds) {
                $marks=implode(',',array_fill(0,count($departmentIds),'?'));
                $departmentCheck=$pdo->prepare('SELECT COUNT(*) FROM departments WHERE ' . recordOwnerWhere('departments') . " AND id IN ($marks)");
                $departmentCheck->execute($departmentIds);
                if ((int)$departmentCheck->fetchColumn()!==count($departmentIds)) jsonResponse(['success'=>false,'message'=>'One or more selected departments are invalid.'],422);
            }
            $items = json_decode((string)($_POST['items_json'] ?? ''), true);
            if ($clientId < 1 || $projectName === '') jsonResponse(['success' => false, 'message' => 'Select a client and enter the project name.'], 422);
            if ($deliveryAt === null || $deliveryLocation === null) jsonResponse(['success' => false, 'message' => 'Enter both the delivery date/time and delivery location.'], 422);
            $clientCheck = $pdo->prepare('SELECT id FROM customers WHERE id=:id AND ' . recordOwnerWhere('customers'));
            $clientCheck->execute(['id' => $clientId]);
            if (!$clientCheck->fetchColumn()) jsonResponse(['success' => false, 'message' => 'Selected client was not found.'], 422);
            if (!is_array($items) || count($items) < 1) jsonResponse(['success' => false, 'message' => 'Add at least one task order item.'], 422);
            if ($deliveryAt !== null) {
                $dateCheck = DateTime::createFromFormat('Y-m-d H:i:s', $deliveryAt);
                if (!$dateCheck || $dateCheck->format('Y-m-d H:i:s') !== $deliveryAt) jsonResponse(['success' => false, 'message' => 'Enter a valid delivery date and time.'], 422);
            }

            $normalizedItems = [];
            foreach ($items as $index => $item) {
                $name = trim((string)($item['item_name'] ?? ''));
                $unit = trim((string)($item['unit'] ?? ''));
                $size = trim((string)($item['size_text'] ?? ''));
                $quantity = $item['quantity'] ?? null;
                $rate = $item['unit_rate'] ?? null;
                if ($name === '' || $unit === '' || !is_numeric($quantity) || (float)$quantity <= 0
                    || abs((float)$quantity * 100 - round((float)$quantity * 100)) > 1e-7 || !is_numeric($rate) || (float)$rate < 0) {
                    jsonResponse(['success' => false, 'message' => 'Each item needs a name, unit, a positive quantity with no more than two decimal places, and a valid rate.'], 422);
                }
                $sizeSqft = sizeToSquareFeet($size);
                $qty = round((float)$quantity, 2);
                $totalUnits = isSquareFootUnit($unit) ? round((float)$sizeSqft * $qty, 3) : $qty;
                $normalizedItems[] = [
                    'id' => (int)($item['id'] ?? 0),
                    'serial_no' => $index + 1,
                    'item_name' => $name,
                    'item_description' => trim((string)($item['item_description'] ?? '')) ?: null,
                    'item_note' => trim((string)($item['item_note'] ?? '')) ?: null,
                    'size_text' => $size ?: null,
                    'size_sqft' => $sizeSqft,
                    'quantity' => $qty,
                    'unit' => $unit,
                    'total_units' => $totalUnits,
                    'unit_rate' => round((float)$rate, 2),
                    'line_total' => round($totalUnits * (float)$rate, 2),
                ];
                if ($normalizedItems[array_key_last($normalizedItems)]['item_note'] !== null && mb_strlen($normalizedItems[array_key_last($normalizedItems)]['item_note']) > 4000) {
                    jsonResponse(['success'=>false,'message'=>'An item note must be 4,000 characters or fewer.'],422);
                }
            }

            $pdo->beginTransaction();
            if ($id > 0) {
                $lockOrder = $pdo->prepare('SELECT id, client_id FROM mt_task_orders WHERE id=:id AND ' . recordEditWhere('mt_task_orders') . ' FOR UPDATE');
                $lockOrder->execute(['id' => $id]);
                $existingOrder = $lockOrder->fetch();
                if (!$existingOrder) { $pdo->rollBack(); jsonResponse(['success' => false, 'message' => 'Task Order not found.'], 404); }
                $lockLines = $pdo->prepare('SELECT id FROM mt_task_order_items WHERE task_order_id=:id FOR UPDATE');
                $lockLines->execute(['id' => $id]);
                $lockLines->fetchAll();
                $existingLinesQuery = $pdo->prepare('SELECT poi.id, poi.quantity, COALESCE(SUM(bi.quantity),0) AS billed_quantity
                    FROM mt_task_order_items poi LEFT JOIN mt_bill_items bi ON bi.task_order_item_id=poi.id
                    WHERE poi.task_order_id=:id GROUP BY poi.id, poi.quantity');
                $existingLinesQuery->execute(['id' => $id]);
                $existingLines = [];
                foreach ($existingLinesQuery->fetchAll() as $line) $existingLines[(int)$line['id']] = $line;
                if ((int)$existingOrder['client_id'] !== $clientId && array_filter($existingLines, static fn(array $line): bool => (float)$line['billed_quantity'] > 0)) {
                    $pdo->rollBack();
                    jsonResponse(['success' => false, 'message' => 'The client cannot be changed after items from this task order have been billed.'], 422);
                }
                $stmt = $pdo->prepare('UPDATE mt_task_orders SET client_id=:client_id, to_number=:to_number, project_name=:project_name, order_type=:order_type, production_status=:production_status, department_ids=:department_ids, delivery_at=:delivery_at, delivery_location=:delivery_location WHERE id=:id');
                $stmt->execute(['client_id' => $clientId, 'to_number' => $taskOrderNumber, 'project_name' => $projectName, 'order_type'=>$orderType, 'production_status'=>$productionStatus, 'department_ids'=>implode(',', $departmentIds), 'delivery_at' => $deliveryAt, 'delivery_location' => $deliveryLocation, 'id' => $id]);
                $orderId = $id;
            } else {
                $existingLines = [];
                $stmt = $pdo->prepare('INSERT INTO mt_task_orders (client_id,to_number,project_name,order_type,production_status,department_ids,delivery_at,delivery_location,created_by) VALUES (:client_id,:to_number,:project_name,:order_type,:production_status,:department_ids,:delivery_at,:delivery_location,:created_by)');
                $stmt->execute(['client_id' => $clientId, 'to_number' => $taskOrderNumber, 'project_name' => $projectName, 'order_type'=>$orderType, 'production_status'=>$productionStatus, 'department_ids'=>implode(',', $departmentIds), 'delivery_at' => $deliveryAt, 'delivery_location' => $deliveryLocation, 'created_by' => currentOwnerId()]);
                $orderId = (int)$pdo->lastInsertId();
            }
            $insertItem = $pdo->prepare('INSERT INTO mt_task_order_items (task_order_id,serial_no,item_name,item_description,item_note,size_text,size_sqft,quantity,unit,total_units,unit_rate,line_total)
                VALUES (:task_order_id,:serial_no,:item_name,:item_description,:item_note,:size_text,:size_sqft,:quantity,:unit,:total_units,:unit_rate,:line_total)');
            $updateItem = $pdo->prepare('UPDATE mt_task_order_items SET serial_no=:serial_no,item_name=:item_name,item_description=:item_description,item_note=:item_note,
                size_text=:size_text,size_sqft=:size_sqft,quantity=:quantity,unit=:unit,total_units=:total_units,unit_rate=:unit_rate,line_total=:line_total
                WHERE id=:item_id AND task_order_id=:task_order_id');
            $deleteItem = $pdo->prepare('DELETE FROM mt_task_order_items WHERE id=:id AND task_order_id=:task_order_id');
            $catalogCheck = $pdo->prepare("SELECT id FROM items
                WHERE " . recordOwnerWhere('items') . " AND item_name=:item_name AND COALESCE(description,'')=COALESCE(:description,'') LIMIT 1");
            $catalogInsert = $pdo->prepare('INSERT INTO items (item_name,description,unit,price,created_by)
                VALUES (:item_name,:description,:unit,:price,:created_by)');
            $keptLineIds = [];
            foreach ($normalizedItems as $item) {
                $lineId = (int)$item['id'];
                $record = $item;
                unset($record['id']);
                if ($lineId > 0) {
                    $existingLine = $existingLines[$lineId] ?? null;
                    if (!$existingLine) {
                        $pdo->rollBack();
                        jsonResponse(['success' => false, 'message' => 'A task order item could not be matched. Reload the TO and try again.'], 409);
                    }
                    if ((float)$record['quantity'] < (float)$existingLine['billed_quantity']) {
                        $pdo->rollBack();
                        jsonResponse(['success' => false, 'message' => 'The item quantity cannot be less than the quantity already billed.'], 422);
                    }
                    $updateItem->execute($record + ['item_id' => $lineId, 'task_order_id' => $orderId]);
                    $keptLineIds[$lineId] = true;
                } else {
                    $insertItem->execute(['task_order_id' => $orderId] + $record);
                    $lineId = (int)$pdo->lastInsertId();
                    $keptLineIds[$lineId] = true;
                }
                $catalogData = [
                    'item_name' => $item['item_name'],
                    'description' => $item['item_description'],
                    'unit' => $item['unit'],
                    'price' => number_format($item['unit_rate'], 2, '.', ''),
                ];
                $catalogCheck->execute(['item_name' => $catalogData['item_name'], 'description' => $catalogData['description']]);
                if (!$catalogCheck->fetchColumn()) {
                    if (!appCan($pdo, 'items', 'add')) {
                        $pdo->rollBack();
                        jsonResponse(['success' => false, 'message' => 'Items add permission is required to add new TO items to the saved item list.'], 403);
                    }
                    $catalogInsert->execute($catalogData + ['created_by' => currentOwnerId()]);
                }
            }
            foreach ($existingLines as $existingLineId => $existingLine) {
                if (isset($keptLineIds[$existingLineId])) continue;
                if ((float)$existingLine['billed_quantity'] > 0) {
                    $pdo->rollBack();
                    jsonResponse(['success' => false, 'message' => 'A billed TO item cannot be removed. Keep the item and adjust its remaining quantity instead.'], 422);
                }
                $deleteItem->execute(['id' => $existingLineId, 'task_order_id' => $orderId]);
            }
            $pdo->commit();
            jsonResponse(['success' => true, 'message' => $id > 0 ? 'Task Order updated.' : 'Task Order saved.', 'id' => $orderId]);
        }

        if ($action === 'delete_task_order' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            $id=(int)($_POST['id']??0);
            $pdo->beginTransaction();
            try {
                $orderQuery=$pdo->prepare('SELECT id FROM mt_task_orders WHERE id=:id AND '.recordOwnerOnlyWhere('mt_task_orders').' FOR UPDATE');
                $orderQuery->execute(['id'=>$id]);
                if(!$orderQuery->fetchColumn()){$pdo->rollBack();jsonResponse(['success'=>false,'message'=>'Task Order not found or unavailable.'],404);}
                $pdo->prepare('DELETE wa FROM mt_employee_assignments wa WHERE wa.task_order_id=:id AND '.recordOwnerWhere('wa'))->execute(['id'=>$id]);
                $stmt=$pdo->prepare('DELETE FROM mt_task_orders WHERE id=:id AND '.recordOwnerOnlyWhere('mt_task_orders'));
                $stmt->execute(['id'=>$id]);
                clearUiPreferencesForScope($pdo,'task_order:'.$id);
                $pdo->commit();
            } catch(Throwable $error) {
                if($pdo->inTransaction())$pdo->rollBack();
                throw $error;
            }
            jsonResponse(['success'=>true,'message'=>'Task Order and its employee assignments deleted.']);
        }

        if ($action === 'list_delivery_task_orders') {
            $stmt=$pdo->prepare('SELECT task_order.id,task_order.client_id,c.company_id,task_order.to_number,task_order.project_name,c.customer_name,co.company_name FROM mt_task_orders task_order INNER JOIN customers c ON c.id=task_order.client_id LEFT JOIN companies co ON co.id=c.company_id WHERE ' . recordOwnerWhere('task_order') . ' ORDER BY task_order.created_at DESC,task_order.id DESC');
            $stmt->execute(); jsonResponse(['success'=>true,'task_orders'=>$stmt->fetchAll()]);
        }

        if ($action === 'get_delivery_task_order_items') {
            $ids=array_values(array_unique(array_filter(array_map('intval',explode(',',(string)($_GET['ids']??''))))));
            if(!$ids) jsonResponse(['success'=>true,'items'=>[]]);
            $marks=implode(',',array_fill(0,count($ids),'?'));
            $stmt=$pdo->prepare('SELECT poi.id AS task_order_item_id,poi.task_order_id,task_order.to_number,task_order.project_name,poi.item_name,poi.item_description,poi.size_text,poi.quantity,poi.unit,poi.total_units FROM mt_task_order_items poi INNER JOIN mt_task_orders task_order ON task_order.id=poi.task_order_id WHERE ' . recordOwnerWhere('task_order') . " AND poi.task_order_id IN ($marks) ORDER BY task_order.id,poi.serial_no,poi.id");
            $stmt->execute($ids); jsonResponse(['success'=>true,'items'=>$stmt->fetchAll()]);
        }

        if ($action === 'list_delivery_challans') {
            $stmt=$pdo->prepare('SELECT dc.*,c.customer_name,c.company_id,co.company_name,(SELECT GROUP_CONCAT(DISTINCT COALESCE(NULLIF(t.to_number,\'\'),t.project_name) ORDER BY t.id SEPARATOR \' / \') FROM mt_delivery_challan_orders dco INNER JOIN mt_task_orders t ON t.id=dco.task_order_id WHERE dco.challan_id=dc.id) AS task_order_references FROM mt_delivery_challans dc LEFT JOIN customers c ON c.id=dc.client_id LEFT JOIN companies co ON co.id=c.company_id WHERE (dc.created_by=:owner OR :admin=1) ORDER BY dc.created_at DESC,dc.id DESC');
            $user=currentAppUser(); $stmt->execute(['owner'=>currentOwnerId(),'admin'=>(int)($user['is_admin']??0)]);$challans=$stmt->fetchAll();$challanIds=array_map('intval',array_column($challans,'id'));$byChallan=[];if($challanIds){$marks=implode(',',array_fill(0,count($challanIds),'?'));$refStmt=$pdo->prepare("SELECT refs.challan_id,t.id,t.to_number,t.project_name FROM (SELECT challan_id,task_order_id FROM mt_delivery_challan_orders WHERE challan_id IN ($marks) UNION SELECT challan_id,task_order_id FROM mt_delivery_challan_items WHERE challan_id IN ($marks) AND task_order_id IS NOT NULL) refs INNER JOIN mt_task_orders t ON t.id=refs.task_order_id ORDER BY t.id");$refStmt->execute(array_merge($challanIds,$challanIds));foreach($refStmt->fetchAll() as $ref)$byChallan[(int)$ref['challan_id']][]=['id'=>(int)$ref['id'],'label'=>$ref['to_number']?:$ref['project_name']];}foreach($challans as &$row){$row['can_delete']=(int)appCan($pdo,'task_orders','delete');$row['task_order_records']=$byChallan[(int)$row['id']]??[];}unset($row);jsonResponse(['success'=>true,'challans'=>$challans]);
        }

        if (in_array($action,['list_delivery_challan_signatories','save_delivery_challan_signatories'],true)) {
            $challanId=(int)($_POST['challan_id']??$_GET['challan_id']??0);
            $editable=$pdo->prepare('SELECT 1 FROM mt_delivery_challans dc WHERE dc.id=? AND '.recordEditWhere('dc'));
            $editable->execute([$challanId]);
            if(!$challanId||!appCan($pdo,'task_orders','edit')||!appCan($pdo,'employees','view')||!$editable->fetchColumn())
                jsonResponse(['success'=>false,'message'=>'Delivery edit and employee view access are required.'],403);
            if($action==='list_delivery_challan_signatories'){
                $q=$pdo->query('SELECT e.id,e.employee_name,e.designation,e.mobile FROM employees e WHERE '.recordOwnerWhere('e').' ORDER BY e.employee_name');
                jsonResponse(['success'=>true,'employees'=>$q->fetchAll()]);
            }
            if($_SERVER['REQUEST_METHOD']!=='POST')jsonResponse(['success'=>false,'message'=>'POST is required.'],405);
            $slot=(string)($_POST['slot']??'');$employeeId=(int)($_POST['employee_id']??0);
            $column=['prepared'=>'prepared_employee_id','delivered'=>'delivered_employee_id'][$slot]??null;
            if(!$column||$employeeId<0)jsonResponse(['success'=>false,'message'=>'Invalid signature selection.'],422);
            $pdo->beginTransaction();
            if($employeeId){
                $q=$pdo->prepare('SELECT e.id FROM employees e WHERE e.id=? AND '.recordOwnerWhere('e').' FOR UPDATE');
                $q->execute([$employeeId]);
                if(!$q->fetchColumn()){$pdo->rollBack();jsonResponse(['success'=>false,'message'=>'Selected employee is unavailable.'],422);}
            }
            $pdo->prepare("INSERT INTO mt_delivery_challan_signatories (challan_id,$column) VALUES (?,?)
                ON DUPLICATE KEY UPDATE $column=VALUES($column)")->execute([$challanId,$employeeId?:null]);
            $pdo->commit();jsonResponse(['success'=>true]);
        }
        if ($action === 'get_delivery_challan') {
            $stmt=$pdo->prepare('SELECT dc.*,c.customer_name,co.company_name,co.address AS client_address FROM mt_delivery_challans dc LEFT JOIN customers c ON c.id=dc.client_id LEFT JOIN companies co ON co.id=c.company_id WHERE dc.id=:id AND (dc.created_by=:owner OR :admin=1)');
            $user=currentAppUser(); $stmt->execute(['id'=>(int)($_GET['id']??0),'owner'=>currentOwnerId(),'admin'=>(int)($user['is_admin']??0)]); $challan=$stmt->fetch();
            if(!$challan) jsonResponse(['success'=>false,'message'=>'Delivery challan not found.'],404);
            $editable=$pdo->prepare('SELECT 1 FROM mt_delivery_challans dc WHERE dc.id=? AND '.recordEditWhere('dc'));
            $editable->execute([$challan['id']]);
            $challan['can_assign_signatories']=appCan($pdo,'task_orders','edit')&&appCan($pdo,'employees','view')&&(bool)$editable->fetchColumn();
            $q=$pdo->prepare('SELECT s.prepared_employee_id,s.delivered_employee_id,
                p.employee_name AS prepared_name,p.designation AS prepared_designation,p.mobile AS prepared_mobile,
                d.employee_name AS delivered_name,d.designation AS delivered_designation
                FROM mt_delivery_challan_signatories s LEFT JOIN employees p ON p.id=s.prepared_employee_id
                LEFT JOIN employees d ON d.id=s.delivered_employee_id WHERE s.challan_id=?');
            $q->execute([$challan['id']]);$challan['signatories']=$q->fetch()?:null;
            $q=$pdo->prepare('SELECT i.*,t.to_number,t.project_name FROM mt_delivery_challan_items i LEFT JOIN mt_task_orders t ON t.id=i.task_order_id WHERE i.challan_id=:id ORDER BY i.serial_no,i.id');$q->execute(['id'=>$challan['id']]);$challan['items']=$q->fetchAll();
            $q=$pdo->prepare('SELECT refs.task_order_id AS id,t.to_number,t.project_name,t.delivery_at FROM (SELECT task_order_id FROM mt_delivery_challan_orders WHERE challan_id=:orders_id UNION SELECT task_order_id FROM mt_delivery_challan_items WHERE challan_id=:items_id AND task_order_id IS NOT NULL) refs INNER JOIN mt_task_orders t ON t.id=refs.task_order_id ORDER BY t.id');$q->execute(['orders_id'=>$challan['id'],'items_id'=>$challan['id']]);$challan['task_orders']=$q->fetchAll();
            $q=$pdo->prepare('SELECT reason,created_at FROM mt_delivery_challan_issues WHERE challan_id=:id ORDER BY id DESC');$q->execute(['id'=>$challan['id']]);$challan['issues']=$q->fetchAll();
            $q=$pdo->prepare('SELECT is_delivered,comment,image_path,created_at FROM mt_delivery_challan_comments WHERE challan_id=:id ORDER BY id DESC');$q->execute(['id'=>$challan['id']]);$challan['comments']=$q->fetchAll();jsonResponse(['success'=>true,'challan'=>$challan]);
        }

        if ($action === 'save_delivery_challan' && $_SERVER['REQUEST_METHOD']==='POST') {
            $subject=trim((string)($_POST['subject']??''));$ids=array_values(array_unique(array_filter(array_map('intval',explode(',',(string)($_POST['task_order_ids']??''))))));$rows=json_decode((string)($_POST['items_json']??''),true);
            if($subject===''||mb_strlen($subject,'UTF-8')>1000)jsonResponse(['success'=>false,'message'=>'Enter a subject (up to 1,000 characters).'],422);
            if(!$ids||!is_array($rows)||!$rows)jsonResponse(['success'=>false,'message'=>'Select Task Orders and include at least one delivery item.'],422);
            $marks=implode(',',array_fill(0,count($ids),'?'));$check=$pdo->prepare('SELECT task_order.id,task_order.client_id,c.company_id FROM mt_task_orders task_order INNER JOIN customers c ON c.id=task_order.client_id WHERE '.recordOwnerWhere('task_order')." AND task_order.id IN ($marks)");$check->execute($ids);$orders=$check->fetchAll();
            if(count($orders)!==count($ids))jsonResponse(['success'=>false,'message'=>'One or more Task Orders are not available.'],422);
            if(count(array_unique(array_map(static fn(array $row): string => (string)($row['company_id'] ?? 'client-'.$row['client_id']),$orders)))!==1)jsonResponse(['success'=>false,'message'=>'A delivery challan can contain Task Orders for one company only.'],422);
            foreach($rows as $row){if(trim((string)($row['item_name']??''))===''||trim((string)($row['unit']??''))===''||!is_numeric($row['quantity']??null)||(float)$row['quantity']<=0||!is_numeric($row['total_units']??null)||(float)$row['total_units']<0)jsonResponse(['success'=>false,'message'=>'Every delivery row needs an item name, unit, and valid quantity and total units.'],422);}
            $numberLock=(int)$pdo->query("SELECT GET_LOCK('mt_delivery_challan_number',10)")->fetchColumn();if($numberLock!==1)jsonResponse(['success'=>false,'message'=>'Another Delivery Challan is being saved. Please try again in a moment.'],409);$pdo->beginTransaction();$prefix='DC-'.date('ymd').'-';$numberQuery=$pdo->prepare('SELECT MAX(CAST(SUBSTRING(challan_number,:start_at) AS UNSIGNED)) FROM mt_delivery_challans WHERE challan_number LIKE :prefix');$numberQuery->execute(['start_at'=>strlen($prefix)+1,'prefix'=>$prefix.'%']);$number=$prefix.str_pad((string)((int)$numberQuery->fetchColumn()+1),4,'0',STR_PAD_LEFT);
            $q=$pdo->prepare('INSERT INTO mt_delivery_challans(challan_number,subject,client_id,created_by) VALUES(:number,:subject,:client,:owner)');$q->execute(['number'=>$number,'subject'=>$subject,'client'=>$orders[0]['client_id'],'owner'=>currentOwnerId()]);$challanId=(int)$pdo->lastInsertId();
            $link=$pdo->prepare('INSERT INTO mt_delivery_challan_orders(challan_id,task_order_id) VALUES(:challan,:order)');foreach($ids as $id)$link->execute(['challan'=>$challanId,'order'=>$id]);
            $insert=$pdo->prepare('INSERT INTO mt_delivery_challan_items(challan_id,task_order_id,task_order_item_id,serial_no,item_name,item_description,size_text,quantity,unit,total_units) VALUES(:challan,:order_id,:item_id,:serial,:name,:description,:size,:quantity,:unit,:units)');
            foreach($rows as $i=>$row){$sourceId=(int)($row['task_order_item_id']??0);$sourceOrder=(int)($row['task_order_id']??0);if($sourceId>0&&(!in_array($sourceOrder,$ids,true)))jsonResponse(['success'=>false,'message'=>'An item source does not match the selected Task Orders.'],422);$insert->execute(['challan'=>$challanId,'order_id'=>$sourceOrder?:null,'item_id'=>$sourceId?:null,'serial'=>$i+1,'name'=>trim((string)$row['item_name']),'description'=>trim((string)($row['item_description']??''))?:null,'size'=>trim((string)($row['size_text']??''))?:null,'quantity'=>round((float)$row['quantity'],3),'unit'=>trim((string)$row['unit']),'units'=>round((float)$row['total_units'],3)]);}
            $pdo->commit();$pdo->query("SELECT RELEASE_LOCK('mt_delivery_challan_number')");jsonResponse(['success'=>true,'id'=>$challanId,'challan_number'=>$number]);
        }

        if ($action === 'update_delivery_challan' && $_SERVER['REQUEST_METHOD']==='POST') {
            $id=(int)($_POST['challan_id']??0);$reason=trim((string)($_POST['edit_reason']??''));$subject=trim((string)($_POST['subject']??''));$ids=array_values(array_unique(array_filter(array_map('intval',explode(',',(string)($_POST['task_order_ids']??''))))));$rows=json_decode((string)($_POST['items_json']??''),true);
            $user=currentAppUser();$owned=$pdo->prepare('SELECT * FROM mt_delivery_challans WHERE id=:id AND (created_by=:owner OR :admin=1)');$owned->execute(['id'=>$id,'owner'=>currentOwnerId(),'admin'=>(int)($user['is_admin']??0)]);$challan=$owned->fetch();
            if(!$challan)jsonResponse(['success'=>false,'message'=>'Delivery challan not found.'],404);
            if($reason==='')jsonResponse(['success'=>false,'message'=>'An edit reason is required.'],422);
            if($subject===''||mb_strlen($subject,'UTF-8')>1000)jsonResponse(['success'=>false,'message'=>'Enter a subject (up to 1,000 characters).'],422);
            if(!$ids||!is_array($rows)||!$rows)jsonResponse(['success'=>false,'message'=>'Select Task Orders and include at least one delivery item.'],422);
            $marks=implode(',',array_fill(0,count($ids),'?'));$check=$pdo->prepare('SELECT task_order.id,task_order.client_id,c.company_id FROM mt_task_orders task_order INNER JOIN customers c ON c.id=task_order.client_id WHERE '.recordOwnerWhere('task_order')." AND task_order.id IN ($marks)");$check->execute($ids);$orders=$check->fetchAll();
            if(count($orders)!==count($ids))jsonResponse(['success'=>false,'message'=>'One or more Task Orders are not available.'],422);
            if(count(array_unique(array_map(static fn(array $row): string => (string)($row['company_id']??'client-'.$row['client_id']),$orders)))!==1)jsonResponse(['success'=>false,'message'=>'A delivery challan can contain Task Orders for one company only.'],422);
            foreach($rows as $row){if(trim((string)($row['item_name']??''))===''||trim((string)($row['unit']??''))===''||!is_numeric($row['quantity']??null)||(float)$row['quantity']<=0||!is_numeric($row['total_units']??null)||(float)$row['total_units']<0)jsonResponse(['success'=>false,'message'=>'Every delivery row needs an item name, unit, and valid quantity and total units.'],422);$sourceId=(int)($row['task_order_item_id']??0);$sourceOrder=(int)($row['task_order_id']??0);if($sourceId&&(!in_array($sourceOrder,$ids,true)))jsonResponse(['success'=>false,'message'=>'An item source does not match the selected Task Orders.'],422);}
            $pdo->beginTransaction();
            $log=$pdo->prepare('INSERT INTO mt_delivery_challan_issues(challan_id,reason,changed_by) VALUES(:id,:reason,:user)');$log->execute(['id'=>$id,'reason'=>$reason,'user'=>currentOwnerId()]);
            $pdo->prepare('DELETE FROM mt_delivery_challan_orders WHERE challan_id=:id')->execute(['id'=>$id]);$pdo->prepare('DELETE FROM mt_delivery_challan_items WHERE challan_id=:id')->execute(['id'=>$id]);
            $link=$pdo->prepare('INSERT INTO mt_delivery_challan_orders(challan_id,task_order_id) VALUES(:challan,:order)');foreach($ids as $orderId)$link->execute(['challan'=>$id,'order'=>$orderId]);
            $insert=$pdo->prepare('INSERT INTO mt_delivery_challan_items(challan_id,task_order_id,task_order_item_id,serial_no,item_name,item_description,size_text,quantity,unit,total_units) VALUES(:challan,:order_id,:item_id,:serial,:name,:description,:size,:quantity,:unit,:units)');foreach($rows as $i=>$row){$sourceId=(int)($row['task_order_item_id']??0);$sourceOrder=(int)($row['task_order_id']??0);$insert->execute(['challan'=>$id,'order_id'=>$sourceOrder?:null,'item_id'=>$sourceId?:null,'serial'=>$i+1,'name'=>trim((string)$row['item_name']),'description'=>trim((string)($row['item_description']??''))?:null,'size'=>trim((string)($row['size_text']??''))?:null,'quantity'=>round((float)$row['quantity'],3),'unit'=>trim((string)$row['unit']),'units'=>round((float)$row['total_units'],3)]);}
            $pdo->prepare('UPDATE mt_delivery_challans SET subject=:subject,client_id=:client,received=0,received_at=NULL,received_image=NULL,delivery_comment=NULL WHERE id=:id')->execute(['subject'=>$subject,'client'=>$orders[0]['client_id'],'id'=>$id]);$pdo->commit();jsonResponse(['success'=>true,'id'=>$id]);
        }

        if ($action === 'save_delivery_comment' && $_SERVER['REQUEST_METHOD']==='POST') {
            $id=(int)($_POST['challan_id']??0);$isDelivered=(int)($_POST['is_delivered']??0)===1?1:0;$comment=trim((string)($_POST['comment']??''));$user=currentAppUser();$q=$pdo->prepare('SELECT * FROM mt_delivery_challans WHERE id=:id AND (created_by=:owner OR :admin=1)');$q->execute(['id'=>$id,'owner'=>currentOwnerId(),'admin'=>(int)($user['is_admin']??0)]);$challan=$q->fetch();if(!$challan)jsonResponse(['success'=>false,'message'=>'Delivery challan not found.'],404);
            if(!$isDelivered&&isset($_FILES['delivery_image'])&&$_FILES['delivery_image']['error']===UPLOAD_ERR_OK)jsonResponse(['success'=>false,'message'=>'Set the delivery status to Delivered before uploading the received challan.'],422);
            $imagePath=null;if(isset($_FILES['delivery_image'])&&$_FILES['delivery_image']['error']===UPLOAD_ERR_OK){$file=$_FILES['delivery_image'];if($file['size']>8*1024*1024)jsonResponse(['success'=>false,'message'=>'The challan photo must be 8 MB or smaller.'],422);$mime=(new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);$ext=['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'][$mime]??null;if(!$ext)jsonResponse(['success'=>false,'message'=>'Upload a JPG, PNG, or WebP photo.'],422);$dir=__DIR__.'/uploads/delivery-challans';if(!is_dir($dir))mkdir($dir,0775,true);$safe=preg_replace('/[^A-Za-z0-9_-]/','_', (string)$challan['challan_number']);$fileName=$safe.'-'.date('YmdHis').'-'.bin2hex(random_bytes(3)).'.'.$ext;if(!move_uploaded_file($file['tmp_name'],$dir.'/'.$fileName))jsonResponse(['success'=>false,'message'=>'Could not store the challan photo.'],500);$imagePath='uploads/delivery-challans/'.$fileName;}
            if(!$isDelivered)$imagePath=null;
            $pdo->beginTransaction();$newImage=$imagePath??($isDelivered?$challan['received_image']:null);$q=$pdo->prepare('UPDATE mt_delivery_challans SET received=:received,received_at=IF(:received_flag=1,NOW(),NULL),received_image=:image,delivery_comment=:comment WHERE id=:id');$q->execute(['received'=>$isDelivered,'received_flag'=>$isDelivered,'image'=>$newImage,'comment'=>$comment?:null,'id'=>$id]);$itemsUpdate=$pdo->prepare('UPDATE mt_delivery_challan_items SET received_quantity=IF(:delivered=1,quantity,NULL),received_total_units=IF(:delivered_units=1,total_units,NULL) WHERE challan_id=:id');$itemsUpdate->execute(['delivered'=>$isDelivered,'delivered_units'=>$isDelivered,'id'=>$id]);$q=$pdo->prepare('INSERT INTO mt_delivery_challan_comments(challan_id,is_delivered,comment,image_path,created_by) VALUES(:id,:delivered,:comment,:image,:user)');$q->execute(['id'=>$id,'delivered'=>$isDelivered,'comment'=>$comment?:null,'image'=>$newImage,'user'=>currentOwnerId()]);$pdo->commit();jsonResponse(['success'=>true]);
        }

        if ($action === 'delete_delivery_challan' && $_SERVER['REQUEST_METHOD']==='POST') {
            $id=(int)($_POST['challan_id']??0);$user=currentAppUser();$q=$pdo->prepare('SELECT received_image FROM mt_delivery_challans WHERE id=:id AND (created_by=:owner OR :admin=1)');$q->execute(['id'=>$id,'owner'=>currentOwnerId(),'admin'=>(int)($user['is_admin']??0)]);$mainImage=$q->fetchColumn();if($mainImage===false)jsonResponse(['success'=>false,'message'=>'Delivery challan not found.'],404);
            $q=$pdo->prepare('SELECT image_path FROM mt_delivery_challan_comments WHERE challan_id=:id AND image_path IS NOT NULL');$q->execute(['id'=>$id]);$paths=array_filter(array_merge([$mainImage],$q->fetchAll(PDO::FETCH_COLUMN)));$pdo->prepare('DELETE FROM mt_delivery_challans WHERE id=:id')->execute(['id'=>$id]);clearUiPreferencesForScope($pdo,'delivery_challan:'.$id);$base=realpath(__DIR__.'/uploads/delivery-challans');if($base)foreach(array_unique($paths) as $path){$full=realpath(__DIR__.'/'.$path);if($full&&str_starts_with($full,$base.DIRECTORY_SEPARATOR))@unlink($full);}jsonResponse(['success'=>true]);
        }

        if ($action === 'receive_delivery_challan' && $_SERVER['REQUEST_METHOD']==='POST') {
            $id=(int)($_POST['challan_id']??0);$actual=json_decode((string)($_POST['received_items_json']??''),true);$reason=trim((string)($_POST['issue_reason']??''));
            $q=$pdo->prepare('SELECT * FROM mt_delivery_challans WHERE id=:id AND (created_by=:owner OR :admin=1)');$user=currentAppUser();$q->execute(['id'=>$id,'owner'=>currentOwnerId(),'admin'=>(int)($user['is_admin']??0)]);$challan=$q->fetch();if(!$challan)jsonResponse(['success'=>false,'message'=>'Delivery challan not found.'],404);
            if(!is_array($actual))jsonResponse(['success'=>false,'message'=>'Received quantities are missing.'],422);
            $q=$pdo->prepare('SELECT id,quantity,total_units,received_quantity,received_total_units FROM mt_delivery_challan_items WHERE challan_id=:id ORDER BY serial_no,id');$q->execute(['id'=>$id]);$items=$q->fetchAll();$hasChange=false;
            $hasCorrection=false;foreach($items as $i=>$item){$entry=$actual[$i]??[];$qty=$entry['quantity']??null;$units=$entry['total_units']??null;if(!is_numeric($qty)||!is_numeric($units)||(float)$qty<0||(float)$units<0)jsonResponse(['success'=>false,'message'=>'Enter valid received quantities for all rows.'],422);if(abs((float)$qty-(float)$item['quantity'])>0.0005||abs((float)$units-(float)$item['total_units'])>0.0005)$hasChange=true;$oldQty=$item['received_quantity']===null?(float)$item['quantity']:(float)$item['received_quantity'];$oldUnits=$item['received_total_units']===null?(float)$item['total_units']:(float)$item['received_total_units'];if(abs((float)$qty-$oldQty)>0.0005||abs((float)$units-$oldUnits)>0.0005)$hasCorrection=true;}
            if(($hasChange||($challan['received']&&$hasCorrection))&&$reason==='')jsonResponse(['success'=>false,'message'=>'A reason is required when correcting or changing received quantities.'],422);
            $pdo->beginTransaction();$upd=$pdo->prepare('UPDATE mt_delivery_challan_items SET received_quantity=:quantity,received_total_units=:units WHERE id=:id AND challan_id=:challan');foreach($items as $i=>$item)$upd->execute(['quantity'=>$actual[$i]['quantity'],'units'=>$actual[$i]['total_units'],'id'=>$item['id'],'challan'=>$id]);
            if($hasChange){$q=$pdo->prepare('INSERT INTO mt_delivery_challan_issues(challan_id,reason,changed_by) VALUES(:id,:reason,:user)');$q->execute(['id'=>$id,'reason'=>$reason,'user'=>currentOwnerId()]);}
            $uploadPath=null;if(isset($_FILES['received_image'])&&$_FILES['received_image']['error']===UPLOAD_ERR_OK){$file=$_FILES['received_image'];if($file['size']>8*1024*1024)jsonResponse(['success'=>false,'message'=>'The challan photo must be 8 MB or smaller.'],422);$mime=(new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);$ext=['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'][$mime]??null;if(!$ext)jsonResponse(['success'=>false,'message'=>'Upload a JPG, PNG, or WebP photo.'],422);$dir=__DIR__.'/uploads/delivery-challans';if(!is_dir($dir))mkdir($dir,0775,true);$numberQuery=$pdo->prepare('SELECT challan_number FROM mt_delivery_challans WHERE id=:id');$numberQuery->execute(['id'=>$id]);$safeNumber=preg_replace('/[^A-Za-z0-9_-]/','_', (string)$numberQuery->fetchColumn());$fileName=$safeNumber.'-'.bin2hex(random_bytes(4)).'.'.$ext;if(!move_uploaded_file($file['tmp_name'],$dir.'/'.$fileName))jsonResponse(['success'=>false,'message'=>'Could not store the challan photo.'],500);$uploadPath='uploads/delivery-challans/'.$fileName;}
            $q=$pdo->prepare('UPDATE mt_delivery_challans SET received=1,received_at=NOW(),received_image=COALESCE(:image,received_image) WHERE id=:id');$q->execute(['image'=>$uploadPath,'id'=>$id]);$pdo->commit();jsonResponse(['success'=>true,'message'=>'Delivery challan marked received.']);
        }

        jsonResponse(['success' => false, 'message' => 'Unknown request.'], 404);
    } catch (PDOException $error) {
        if ($pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
        error_log('[MT_Project] API action ' . (string)$action . ' failed: ' . $error->getMessage());
        if (in_array($action, ['save_requisition', 'update_requisition'], true) && (string)$error->getCode() === '23000') {
            jsonResponse(['success' => false, 'message' => 'This item, description, and unit combination could not be saved. Refresh the form and try again.'], 409);
        }
        if (in_array($action, ['save_company', 'save_department'], true) && (string)$error->getCode() === '23000') {
            jsonResponse(['success' => false, 'message' => 'This name is already saved. Search for it and select it.'], 409);
        }
        jsonResponse(['success' => false, 'message' => 'Could not save the information. Please check the fields and try again.'], 500);
    }
}
header('Location: dashboard.php');
exit;
