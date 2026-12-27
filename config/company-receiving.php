<?php
declare(strict_types=1);

function receivingMethodsForCompany(PDO $pdo, int $companyId): array
{
    if ($companyId < 1) return [];
    $query = $pdo->prepare('SELECT m.* FROM mt_company_receiving_methods m
        INNER JOIN mt_company_receiving_method_companies c ON c.method_id=m.id
        WHERE c.company_id=? AND m.is_active=1 ORDER BY m.id');
    $query->execute([$companyId]);
    return $query->fetchAll();
}

function listCompanyReceivingMethods(PDO $pdo): array
{
    $methods = $pdo->query('SELECT * FROM mt_company_receiving_methods ORDER BY id')->fetchAll();
    $links = $pdo->query('SELECT method_id,company_id FROM mt_company_receiving_method_companies')->fetchAll();
    $ids = [];
    foreach ($links as $link) $ids[(int)$link['method_id']][] = (int)$link['company_id'];
    foreach ($methods as &$method) $method['company_ids'] = $ids[(int)$method['id']] ?? [];
    unset($method);
    return ['methods'=>$methods, 'companies'=>$pdo->query('SELECT id,company_name FROM companies ORDER BY company_name,id')->fetchAll()];
}

function saveCompanyReceivingMethod(PDO $pdo, array $input): int
{
    $field = static function(string $key, int $limit) use ($input): string {
        $value = $input[$key] ?? '';
        if (!is_string($value)) throw new InvalidArgumentException('Invalid payment method field.');
        $value = trim($value);
        if (mb_strlen($value) > $limit) throw new InvalidArgumentException('A payment method field is too long.');
        return $value;
    };
    $type = $field('method_type',20);
    $label = $type==='bank' ? $field('bank_name',190) : $field('label',190);
    if ($label === '' || !in_array($type,['bank','wallet','cash','other'],true))
        throw new InvalidArgumentException('Enter a method name and select a type.');
    if ($type==='bank' && ($field('account_name',190)==='' || $field('account_number',100)===''))
        throw new InvalidArgumentException('Enter A/C Name and A/C Number.');
    $id = filter_var($input['id'] ?? 0,FILTER_VALIDATE_INT);
    if ($id === false || $id < 0) throw new InvalidArgumentException('Invalid payment method ID.');
    $rawIds = $input['company_ids'] ?? [];
    if (!is_array($rawIds)) throw new InvalidArgumentException('Invalid company selection.');
    $companyIds = [];
    foreach ($rawIds as $value) {
        if (!is_scalar($value) || !ctype_digit((string)$value) || (int)$value < 1) throw new InvalidArgumentException('Invalid company selection.');
        $companyIds[] = (int)$value;
    }
    $companyIds = array_values(array_unique($companyIds));
    $values = [
        'label'=>$label, 'method_type'=>$type,
        'account_name'=>in_array($type,['bank','wallet'],true)?$field('account_name',190):'',
        'account_number'=>in_array($type,['bank','wallet'],true)?$field('account_number',100):'',
        'bank_name'=>$type==='bank'?$field('bank_name',190):'',
        'branch'=>$type==='bank'?$field('branch',190):'',
        'routing_number'=>$type==='bank'?$field('routing_number',100):'',
        'wallet_provider'=>$type==='wallet'?$field('wallet_provider',100):'',
        'instructions'=>$field('instructions',2000),
        'is_active'=>isset($input['is_active']) && $input['is_active']==='1'?1:0
    ];
    $pdo->beginTransaction();
    try {
        if ($companyIds) {
            $marks = implode(',',array_fill(0,count($companyIds),'?'));
            $q = $pdo->prepare("SELECT id FROM companies WHERE id IN ($marks)");
            $q->execute($companyIds);
            if (count($q->fetchAll()) !== count($companyIds)) throw new InvalidArgumentException('A selected company no longer exists.');
        }
        if ($id) {
            $q=$pdo->prepare('SELECT * FROM mt_company_receiving_methods WHERE id=? FOR UPDATE');
            $q->execute([$id]);
            $existing=$q->fetch();
            if (!$existing) throw new InvalidArgumentException('Payment method not found.');
            if (!array_key_exists('instructions',$input)) $values['instructions']=$existing['instructions'];
            $assign=implode(',',array_map(static fn($key)=>"$key=:$key",array_keys($values)));
            $pdo->prepare("UPDATE mt_company_receiving_methods SET $assign WHERE id=:id")->execute($values+['id'=>$id]);
        } else {
            $columns=implode(',',array_keys($values));
            $marks=implode(',',array_map(static fn($key)=>":$key",array_keys($values)));
            $pdo->prepare("INSERT INTO mt_company_receiving_methods ($columns) VALUES ($marks)")->execute($values);
            $id=(int)$pdo->lastInsertId();
        }
        $pdo->prepare('DELETE FROM mt_company_receiving_method_companies WHERE method_id=?')->execute([$id]);
        $insert=$pdo->prepare('INSERT INTO mt_company_receiving_method_companies (method_id,company_id) VALUES (?,?)');
        foreach ($companyIds as $companyId) $insert->execute([$id,$companyId]);
        $pdo->commit();
        return $id;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}
