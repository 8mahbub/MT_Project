<?php
declare(strict_types=1);

function migrateLegacyTaskOrderSchema(PDO $pdo): void
{
    $hasTable=static function(string $table)use($pdo):bool{$stmt=$pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=:table');$stmt->execute(['table'=>$table]);return (int)$stmt->fetchColumn()>0;};
    $hasRows=static function(string $table)use($pdo):bool{return (int)$pdo->query("SELECT COUNT(*) FROM `$table`")->fetchColumn()>0;};
    $hasColumn=static function(string $table,string $column)use($pdo):bool{$stmt=$pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=:table AND COLUMN_NAME=:column');$stmt->execute(['table'=>$table,'column'=>$column]);return (int)$stmt->fetchColumn()>0;};
    foreach([['mt_purchase_order_items','mt_task_order_items'],['mt_purchase_orders','mt_task_orders']] as [$old,$new]){
        $oldExists=$hasTable($old);$newExists=$hasTable($new);
        if($oldExists&&$newExists){
            if($hasRows($old))throw new RuntimeException("Both legacy and Task Order tables contain data: $old, $new. Resolve the duplicate tables before continuing.");
            $pdo->exec("DROP TABLE `$old`");
            $oldExists=false;
        }
        if($oldExists)$pdo->exec("RENAME TABLE `$old` TO `$new`");
    }
    $legacyTableMap=[
        'client_po_items'=>'client_task_order_items',
        'po_other_costs'=>'client_task_order_costs',
        'po_item_materials'=>'client_task_order_materials',
        'client_pos'=>'client_task_orders',
        'purchase_orders'=>'job_task_orders',
    ];
    $legacyRenames=[];
    foreach($legacyTableMap as $old=>$new){
        $oldExists=$hasTable($old);$newExists=$hasTable($new);
        if($oldExists&&$newExists)throw new RuntimeException("Both legacy and Task Order tables exist: $old, $new.");
        if($oldExists)$legacyRenames[]="`$old` TO `$new`";
    }
    if($legacyRenames)$pdo->exec('RENAME TABLE '.implode(', ',$legacyRenames));
    foreach([
        ['mt_task_orders','po_number','to_number','VARCHAR(100) NULL'],
        ['client_task_orders','po_code','task_order_code','VARCHAR(36) NULL'],
        ['client_task_orders','po_number','task_order_number','VARCHAR(120) NOT NULL'],
        ['client_task_orders','po_issue_date','task_order_issue_date','DATE NULL'],
        ['client_task_orders','po_amount','task_order_amount','DECIMAL(14,2) NOT NULL DEFAULT 0.00'],
        ['client_task_order_items','po_id','task_order_id','BIGINT UNSIGNED NOT NULL'],
        ['client_task_order_costs','po_id','task_order_id','BIGINT UNSIGNED NOT NULL'],
        ['job_task_orders','po_number','task_order_number','VARCHAR(100) NOT NULL'],
        ['job_task_orders','po_date','task_order_date','DATE NULL'],
        ['mt_task_order_items','purchase_order_id','task_order_id','INT UNSIGNED NOT NULL'],
        ['mt_bill_items','purchase_order_id','task_order_id','INT UNSIGNED NOT NULL'],
        ['mt_bill_items','purchase_order_item_id','task_order_item_id','INT UNSIGNED NOT NULL'],
    ] as [$table,$old,$new,$definition]){
        if(!$hasTable($table))continue;
        $oldExists=$hasColumn($table,$old);$newExists=$hasColumn($table,$new);
        if($oldExists&&$newExists)throw new RuntimeException("Both legacy and Task Order columns exist: $table.$old, $table.$new.");
        if($oldExists)$pdo->exec("ALTER TABLE `$table` CHANGE COLUMN `$old` `$new` $definition");
    }
    foreach([
        ['mt_task_orders','idx_purchase_orders_client','idx_task_orders_client'],
        ['mt_task_orders','idx_purchase_orders_created','idx_task_orders_created'],
        ['mt_task_order_items','idx_po_items_order','idx_task_order_items_order'],
        ['mt_bill_items','idx_mt_bill_items_po','idx_mt_bill_items_task_order'],
        ['mt_bill_items','idx_mt_bill_items_po_line','idx_mt_bill_items_task_order_line'],
        ['client_task_orders','po_code','uq_client_task_order_code'],
        ['client_task_orders','idx_client_po','idx_client_task_order'],
        ['client_task_orders','idx_client_po_status','idx_client_task_order_status'],
        ['client_task_orders','idx_client_po_date','idx_client_task_order_date'],
        ['client_task_order_items','idx_client_po_item','idx_client_task_order_item'],
        ['client_task_order_costs','fk_po_cost_item','idx_task_order_cost_item'],
        ['client_task_order_costs','idx_po_other_cost','idx_task_order_other_cost'],
        ['client_task_order_materials','idx_po_material_item','idx_task_order_material_item'],
        ['job_task_orders','idx_po_order','idx_job_task_orders_order'],
    ] as [$table,$old,$new]){
        if(!$hasTable($table))continue;
        $stmt=$pdo->prepare('SELECT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=:table AND INDEX_NAME IN (:old,:new) GROUP BY INDEX_NAME');$stmt->execute(['table'=>$table,'old'=>$old,'new'=>$new]);$indexes=$stmt->fetchAll(PDO::FETCH_COLUMN);
        if(in_array($old,$indexes,true)&&!in_array($new,$indexes,true))$pdo->exec("ALTER TABLE `$table` RENAME INDEX `$old` TO `$new`");
    }
    $renameForeignKey=static function(string $table,string $old,string $new,string $definition)use($pdo,$hasTable):void{
        if(!$hasTable($table))return;
        $stmt=$pdo->prepare('SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME=:table AND CONSTRAINT_TYPE=\'FOREIGN KEY\' AND CONSTRAINT_NAME IN (:old,:new)');$stmt->execute(['table'=>$table,'old'=>$old,'new'=>$new]);$keys=$stmt->fetchAll(PDO::FETCH_COLUMN);
        if(in_array($old,$keys,true)&&!in_array($new,$keys,true))$pdo->exec("ALTER TABLE `$table` DROP FOREIGN KEY `$old`, ADD CONSTRAINT `$new` $definition");
    };
    $renameForeignKey('mt_task_orders','fk_purchase_orders_client','fk_task_orders_client','FOREIGN KEY (client_id) REFERENCES customers(id) ON UPDATE CASCADE');
    $renameForeignKey('mt_task_order_items','fk_mt_po_items_order','fk_mt_task_order_items_order','FOREIGN KEY (task_order_id) REFERENCES mt_task_orders(id) ON UPDATE CASCADE ON DELETE CASCADE');
    $renameForeignKey('mt_bill_items','fk_mt_bill_items_po','fk_mt_bill_items_task_order','FOREIGN KEY (task_order_id) REFERENCES mt_task_orders(id) ON UPDATE CASCADE');
    $renameForeignKey('mt_bill_items','fk_mt_bill_items_po_line','fk_mt_bill_items_task_order_line','FOREIGN KEY (task_order_item_id) REFERENCES mt_task_order_items(id) ON UPDATE CASCADE');
    $renameForeignKey('client_task_order_items','fk_client_po_item','fk_client_task_order_item','FOREIGN KEY (task_order_id) REFERENCES client_task_orders(id) ON DELETE CASCADE');
    $renameForeignKey('client_task_order_costs','fk_po_cost_item','fk_task_order_cost_item','FOREIGN KEY (item_id) REFERENCES client_task_order_items(id) ON DELETE SET NULL');
    $renameForeignKey('client_task_order_costs','fk_po_cost_order','fk_task_order_cost_order','FOREIGN KEY (task_order_id) REFERENCES client_task_orders(id) ON DELETE CASCADE');
    $renameForeignKey('client_task_order_materials','fk_po_material_item','fk_task_order_material_item','FOREIGN KEY (item_id) REFERENCES client_task_order_items(id) ON DELETE CASCADE');
    $renameForeignKey('job_task_orders','fk_po_order','fk_job_task_orders_order','FOREIGN KEY (order_id) REFERENCES job_orders(id) ON DELETE CASCADE');
}

function ensureEmployeeWorkSchema(PDO $pdo): void
{
    $exists = $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mt_task_orders'")->fetchColumn();
    if (!(int)$exists) return;
    $status = $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mt_task_orders' AND COLUMN_NAME='production_status'")->fetchColumn();
    if (!(int)$status) $pdo->exec("ALTER TABLE mt_task_orders ADD COLUMN production_status ENUM('Open','In Progress','On Hold','Completed','Cancelled') NOT NULL DEFAULT 'Open' AFTER department_ids");
    $pdo->exec("CREATE TABLE IF NOT EXISTS mt_employee_assignments (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        department_id INT UNSIGNED NOT NULL,
        employee_id INT UNSIGNED NOT NULL,
        task_order_id INT UNSIGNED NULL,
        title VARCHAR(190) NOT NULL,
        details TEXT NULL,
        status ENUM('Pending','In Progress','On Hold','Completed','Cancelled') NOT NULL DEFAULT 'Pending',
        due_at DATETIME NULL,
        assigned_by INT UNSIGNED NULL,
        created_by INT UNSIGNED NULL,
        completed_at DATETIME NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_mt_employee_assignments_department (department_id,status,due_at),
        KEY idx_mt_employee_assignments_employee (employee_id,status,due_at),
        KEY idx_mt_employee_assignments_task_order (task_order_id),
        CONSTRAINT fk_mt_employee_assignments_department FOREIGN KEY (department_id) REFERENCES departments(id) ON UPDATE CASCADE ON DELETE RESTRICT,
        CONSTRAINT fk_mt_employee_assignments_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON UPDATE CASCADE ON DELETE RESTRICT,
        CONSTRAINT fk_mt_employee_assignments_task_order FOREIGN KEY (task_order_id) REFERENCES mt_task_orders(id) ON UPDATE CASCADE ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $itemColumn = $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mt_employee_assignments' AND COLUMN_NAME='task_order_item_id'")->fetchColumn();
    if (!(int)$itemColumn) $pdo->exec("ALTER TABLE mt_employee_assignments ADD COLUMN task_order_item_id INT UNSIGNED NULL AFTER task_order_id");
    $itemIndex = $pdo->query("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mt_employee_assignments' AND INDEX_NAME='idx_mt_employee_assignments_item'")->fetchColumn();
    if (!(int)$itemIndex) $pdo->exec("ALTER TABLE mt_employee_assignments ADD KEY idx_mt_employee_assignments_item (task_order_item_id)");
    $itemForeignKey = $pdo->query("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='mt_employee_assignments' AND CONSTRAINT_NAME='fk_mt_employee_assignments_item'")->fetchColumn();
    if (!(int)$itemForeignKey) $pdo->exec("ALTER TABLE mt_employee_assignments ADD CONSTRAINT fk_mt_employee_assignments_item FOREIGN KEY (task_order_item_id) REFERENCES mt_task_order_items(id) ON UPDATE CASCADE ON DELETE SET NULL");
    $taskOrderDeleteRule=$pdo->query("SELECT DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='mt_employee_assignments' AND CONSTRAINT_NAME='fk_mt_employee_assignments_task_order'")->fetchColumn();
    if ($taskOrderDeleteRule !== false && strtoupper((string)$taskOrderDeleteRule) !== 'CASCADE') {
        try {
            $pdo->exec("ALTER TABLE mt_employee_assignments DROP FOREIGN KEY fk_mt_employee_assignments_task_order, ADD CONSTRAINT fk_mt_employee_assignments_task_order FOREIGN KEY (task_order_id) REFERENCES mt_task_orders(id) ON UPDATE CASCADE ON DELETE CASCADE");
        } catch (Throwable $error) {
            // The delete endpoint removes linked assignments transactionally even when this optional FK upgrade is unavailable.
            error_log('MT_Project: could not upgrade employee assignment Task Order foreign key: '.$error->getMessage());
        }
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS mt_employee_assignment_updates (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        assignment_id BIGINT UNSIGNED NOT NULL,
        progress_note TEXT NOT NULL,
        status ENUM('Pending','In Progress','On Hold','Completed','Cancelled') NOT NULL,
        updated_by INT UNSIGNED NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_mt_employee_assignment_updates_history (assignment_id,created_at),
        CONSTRAINT fk_mt_employee_assignment_updates_assignment FOREIGN KEY (assignment_id) REFERENCES mt_employee_assignments(id) ON UPDATE CASCADE ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    foreach (['mt_employee_assignments','mt_employee_assignment_updates'] as $table) {
        $statusType=$pdo->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=".$pdo->quote($table)." AND COLUMN_NAME='status'")->fetchColumn();
        if (is_string($statusType) && !str_contains($statusType,"'On Hold'")) $pdo->exec("ALTER TABLE `{$table}` MODIFY status ENUM('Pending','In Progress','On Hold','Completed','Cancelled') NOT NULL DEFAULT 'Pending'");
    }
}

function ensureRequisitionMaterialVariantSchema(PDO $pdo): void
{
    $table = $pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mt_requisition_materials'");
    $table->execute();
    if (!(int)$table->fetchColumn()) return;

    $column = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mt_requisition_materials' AND COLUMN_NAME='description_key'");
    $column->execute();
    if (!(int)$column->fetchColumn()) $pdo->exec("ALTER TABLE mt_requisition_materials ADD COLUMN description_key CHAR(64) NOT NULL DEFAULT '' AFTER description");

    foreach (['uq_mt_requisition_material_owner_name','uq_mt_requisition_material_owner_name_unit'] as $indexName) {
        $index = $pdo->prepare("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mt_requisition_materials' AND INDEX_NAME=:index_name");
        $index->execute(['index_name' => $indexName]);
        if ((int)$index->fetchColumn()) $pdo->exec('ALTER TABLE mt_requisition_materials DROP INDEX ' . $indexName);
    }

    $oldMaterials = $pdo->query("SELECT id,description FROM mt_requisition_materials WHERE description_key=''")->fetchAll();
    if ($oldMaterials) {
        $update = $pdo->prepare('UPDATE mt_requisition_materials SET description_key=:key WHERE id=:id');
        foreach ($oldMaterials as $material) $update->execute(['key' => hash('sha256', mb_strtolower(trim((string)($material['description'] ?? '')), 'UTF-8')), 'id' => (int)$material['id']]);
    }

    $unique = $pdo->prepare("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mt_requisition_materials' AND INDEX_NAME='uq_mt_requisition_material_owner_name_unit_desc'");
    $unique->execute();
    if (!(int)$unique->fetchColumn()) $pdo->exec('ALTER TABLE mt_requisition_materials ADD UNIQUE KEY uq_mt_requisition_material_owner_name_unit_desc (created_by,item_name,unit,description_key)');
}

function ensureTaskOrderItemNoteSchema(PDO $pdo): void
{
    $column = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mt_task_order_items' AND COLUMN_NAME='item_note'");
    $column->execute();
    if ((int)$column->fetchColumn()) return;
    $table = $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mt_task_order_items'")->fetchColumn();
    if ((int)$table) $pdo->exec('ALTER TABLE mt_task_order_items ADD COLUMN item_note TEXT NULL AFTER item_description');
}

function ensureCoreSchema(PDO $pdo): void
{
    // Run DDL/data migrations once per version, never on every page/API request.
    $markerKey='schema_bootstrap_20261130_v1';
    $markerTable=$pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mt_schema_migrations'");
    $markerTable->execute();
    if(!(int)$markerTable->fetchColumn())$pdo->exec("CREATE TABLE IF NOT EXISTS mt_schema_migrations (migration_key VARCHAR(100) NOT NULL PRIMARY KEY,completed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $uiPreferenceMarker=$pdo->prepare('SELECT 1 FROM mt_schema_migrations WHERE migration_key=:key LIMIT 1');
    $uiPreferenceMarker->execute(['key'=>'ui_preferences_v2']);
    if(!$uiPreferenceMarker->fetchColumn()){
        $preferenceLock=$pdo->query("SELECT GET_LOCK('mt_ui_preferences_schema_v2',30)")->fetchColumn();
        if((int)$preferenceLock!==1)throw new RuntimeException('Could not acquire the UI preferences schema migration lock.');
        try{
            $uiPreferenceMarker->execute(['key'=>'ui_preferences_v2']);
            if(!$uiPreferenceMarker->fetchColumn()){
                $preferenceTable=$pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mt_ui_preferences'");
                $preferenceTable->execute();
                if(!(int)$preferenceTable->fetchColumn()){
                    $pdo->exec("CREATE TABLE mt_ui_preferences (
                        user_id INT UNSIGNED NOT NULL,
                        scope_key VARCHAR(80) NOT NULL,
                        preference_key VARCHAR(80) NOT NULL,
                        preference_value MEDIUMTEXT NOT NULL,
                        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                        PRIMARY KEY (user_id,scope_key,preference_key),
                        KEY idx_mt_ui_preferences_scope (scope_key)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
                }else{
                    $scopeColumn=$pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mt_ui_preferences' AND COLUMN_NAME='scope_key'");
                    $scopeColumn->execute();
                    if(!(int)$scopeColumn->fetchColumn())$pdo->exec("ALTER TABLE mt_ui_preferences ADD COLUMN scope_key VARCHAR(80) NOT NULL DEFAULT 'legacy' AFTER user_id");
                    $pdo->exec('ALTER TABLE mt_ui_preferences DROP PRIMARY KEY, MODIFY preference_key VARCHAR(80) NOT NULL, ADD PRIMARY KEY (user_id,scope_key,preference_key)');
                    $scopeIndex=$pdo->prepare("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mt_ui_preferences' AND INDEX_NAME='idx_mt_ui_preferences_scope'");
                    $scopeIndex->execute();
                    if(!(int)$scopeIndex->fetchColumn())$pdo->exec('ALTER TABLE mt_ui_preferences ADD KEY idx_mt_ui_preferences_scope (scope_key)');
                }
                $pdo->prepare('INSERT IGNORE INTO mt_schema_migrations (migration_key) VALUES (:key)')->execute(['key'=>'ui_preferences_v2']);
            }
        }finally{
            $pdo->query("SELECT RELEASE_LOCK('mt_ui_preferences_schema_v2')");
        }
    }
    // Keep the bill reference/custom-number migration independent of the main bootstrap marker.
    ensureBillNumberSchema($pdo);
    $billVatTable = $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mt_bills'")->fetchColumn();
    if ((int)$billVatTable) {
        $billVatColumn = $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mt_bills' AND COLUMN_NAME='vat_included'")->fetchColumn();
        if (!(int)$billVatColumn) $pdo->exec('ALTER TABLE mt_bills ADD COLUMN vat_included TINYINT(1) NOT NULL DEFAULT 0 AFTER total_amount');
    }

    // Item notes belong to a single Task Order line, never to the shared item catalogue.
    ensureTaskOrderItemNoteSchema($pdo);
    $challanTableExists=$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mt_delivery_challans'")->fetchColumn();
    if((int)$challanTableExists){
        $challanSubjectColumn=$pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mt_delivery_challans' AND COLUMN_NAME='subject'")->fetchColumn();
        if(!(int)$challanSubjectColumn)$pdo->exec('ALTER TABLE mt_delivery_challans ADD COLUMN subject TEXT NULL AFTER challan_number');
    }
    // Apply this small material history migration even when the main schema bootstrap has already run.
    $materialHistoryTable = $pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mt_requisition_material_price_history'");
    $materialHistoryTable->execute();
    if ((int)$materialHistoryTable->fetchColumn()) {
        $historyUnitColumn = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mt_requisition_material_price_history' AND COLUMN_NAME='unit'");
        $historyUnitColumn->execute();
        if (!(int)$historyUnitColumn->fetchColumn()) $pdo->exec('ALTER TABLE mt_requisition_material_price_history ADD COLUMN unit VARCHAR(60) NULL AFTER new_price');
        $requisitionLinesTable = $pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mt_requisition_lines'");
        $requisitionLinesTable->execute();
        if ((int)$requisitionLinesTable->fetchColumn()) $pdo->exec("UPDATE mt_requisition_material_price_history h INNER JOIN mt_requisition_materials mat ON mat.id=h.material_id SET h.unit=COALESCE((SELECT line.unit FROM mt_requisition_lines line WHERE line.material_id=h.material_id AND line.requisition_id=h.requisition_id ORDER BY line.id LIMIT 1),mat.unit) WHERE h.unit IS NULL");
    }
    $marker=$pdo->prepare('SELECT 1 FROM mt_schema_migrations WHERE migration_key=:key LIMIT 1');
    $marker->execute(['key'=>$markerKey]);
    if($marker->fetchColumn()){ensureRequisitionMaterialVariantSchema($pdo);ensureEmployeeWorkSchema($pdo);return;}
    $lock=$pdo->query("SELECT GET_LOCK('mt_project_schema_bootstrap',30)")->fetchColumn();
    if((int)$lock!==1)throw new RuntimeException('Could not acquire the database schema migration lock.');
    $marker->execute(['key'=>$markerKey]);
    if($marker->fetchColumn()){ensureRequisitionMaterialVariantSchema($pdo);ensureEmployeeWorkSchema($pdo);$pdo->query("SELECT RELEASE_LOCK('mt_project_schema_bootstrap')");return;}

    $pdo->exec("CREATE TABLE IF NOT EXISTS mt_app_settings (
        setting_key VARCHAR(80) NOT NULL PRIMARY KEY,
        setting_value TEXT NULL,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    migrateLegacyTaskOrderSchema($pdo);

    $pdo->exec("CREATE TABLE IF NOT EXISTS companies (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        company_name VARCHAR(190) NOT NULL,
        contact_person VARCHAR(150) NULL,
        phone VARCHAR(40) NULL,
        email VARCHAR(190) NULL,
        address TEXT NULL,
        website VARCHAR(255) NULL,
        notes TEXT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_companies_name (company_name)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS customers (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        customer_name VARCHAR(150) NOT NULL,
        designation VARCHAR(120) NULL,
        company_id INT UNSIGNED NULL,
        phone VARCHAR(40) NULL,
        alternate_phone VARCHAR(40) NULL,
        email VARCHAR(190) NULL,
        notes TEXT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_customers_company (company_id),
        CONSTRAINT fk_customers_company FOREIGN KEY (company_id) REFERENCES companies(id)
            ON UPDATE CASCADE ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS items (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        item_name VARCHAR(190) NOT NULL,
        description TEXT NULL,
        unit VARCHAR(60) NULL,
        price DECIMAL(12,2) NOT NULL DEFAULT 0.00,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    // Older versions included category_id. Keep those rows and their category links,
    // but allow new category-free items to be stored with category_id = NULL.
    $legacyCategoryColumn = $pdo->query("SELECT IS_NULLABLE FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'items' AND COLUMN_NAME = 'category_id'")->fetchColumn();
    if ($legacyCategoryColumn === 'NO') {
        $pdo->exec('ALTER TABLE items MODIFY category_id INT UNSIGNED NULL');
    }

    $pdo->exec("CREATE TABLE IF NOT EXISTS departments (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        department_name VARCHAR(150) NOT NULL,
        key_activities TEXT NULL,
        description TEXT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_departments_name (department_name)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS employees (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        employee_name VARCHAR(150) NOT NULL,
        address TEXT NULL,
        mobile VARCHAR(40) NULL,
        department_id INT UNSIGNED NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_employees_department (department_id),
        CONSTRAINT fk_employees_department FOREIGN KEY (department_id) REFERENCES departments(id)
            ON UPDATE CASCADE ON DELETE RESTRICT
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS mt_task_orders (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        client_id INT UNSIGNED NOT NULL,
        to_number VARCHAR(100) NULL,
        project_name VARCHAR(190) NOT NULL,
        delivery_at DATETIME NULL,
        delivery_location VARCHAR(255) NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_task_orders_client (client_id),
        KEY idx_task_orders_created (created_at),
        CONSTRAINT fk_task_orders_client FOREIGN KEY (client_id) REFERENCES customers(id)
            ON UPDATE CASCADE ON DELETE RESTRICT
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS mt_task_order_items (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        task_order_id INT UNSIGNED NOT NULL,
        serial_no INT UNSIGNED NOT NULL,
        item_name VARCHAR(190) NOT NULL,
        item_description TEXT NULL,
        item_note TEXT NULL,
        size_text VARCHAR(100) NULL,
        size_sqft DECIMAL(12,4) NULL,
        quantity DECIMAL(12,3) NOT NULL DEFAULT 0,
        unit VARCHAR(40) NOT NULL,
        total_units DECIMAL(12,3) NOT NULL DEFAULT 0,
        unit_rate DECIMAL(12,2) NOT NULL DEFAULT 0,
        line_total DECIMAL(14,2) NOT NULL DEFAULT 0,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_task_order_items_order (task_order_id),
        CONSTRAINT fk_mt_task_order_items_order FOREIGN KEY (task_order_id) REFERENCES mt_task_orders(id)
            ON UPDATE CASCADE ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $taskOrderColumns = $pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mt_task_orders'")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('order_type', $taskOrderColumns, true)) $pdo->exec("ALTER TABLE mt_task_orders ADD COLUMN order_type VARCHAR(190) NOT NULL DEFAULT 'Production Order' AFTER project_name");
    if (!in_array('department_ids', $taskOrderColumns, true)) $pdo->exec('ALTER TABLE mt_task_orders ADD COLUMN department_ids TEXT NULL AFTER order_type');

    $pdo->exec("CREATE TABLE IF NOT EXISTS mt_delivery_challans (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        challan_number VARCHAR(50) NOT NULL,
        subject TEXT NULL,
        client_id INT UNSIGNED NULL,
        received TINYINT(1) NOT NULL DEFAULT 0,
        received_at DATETIME NULL,
        received_image VARCHAR(255) NULL,
        delivery_comment TEXT NULL,
        created_by INT UNSIGNED NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_delivery_challan_number (challan_number), KEY idx_delivery_challan_client (client_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS mt_delivery_challan_orders (
        challan_id INT UNSIGNED NOT NULL, task_order_id INT UNSIGNED NOT NULL,
        PRIMARY KEY (challan_id,task_order_id),
        CONSTRAINT fk_delivery_challan_orders_challan FOREIGN KEY (challan_id) REFERENCES mt_delivery_challans(id) ON DELETE CASCADE,
        CONSTRAINT fk_delivery_challan_orders_order FOREIGN KEY (task_order_id) REFERENCES mt_task_orders(id) ON DELETE RESTRICT
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS mt_delivery_challan_items (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, challan_id INT UNSIGNED NOT NULL,
        task_order_id INT UNSIGNED NULL, task_order_item_id INT UNSIGNED NULL,
        serial_no INT UNSIGNED NOT NULL, item_name VARCHAR(190) NOT NULL, item_description TEXT NULL,
        size_text VARCHAR(100) NULL, quantity DECIMAL(12,3) NOT NULL DEFAULT 0, unit VARCHAR(40) NOT NULL,
        total_units DECIMAL(12,3) NOT NULL DEFAULT 0, received_quantity DECIMAL(12,3) NULL,
        received_total_units DECIMAL(12,3) NULL,
        KEY idx_delivery_challan_item (challan_id),
        CONSTRAINT fk_delivery_challan_items_challan FOREIGN KEY (challan_id) REFERENCES mt_delivery_challans(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS mt_delivery_challan_issues (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, challan_id INT UNSIGNED NOT NULL,
        reason TEXT NOT NULL, changed_by INT UNSIGNED NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_delivery_challan_issue (challan_id,id),
        CONSTRAINT fk_delivery_challan_issue_challan FOREIGN KEY (challan_id) REFERENCES mt_delivery_challans(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $challanColumns = $pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mt_delivery_challans'")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('delivery_comment', $challanColumns, true)) $pdo->exec('ALTER TABLE mt_delivery_challans ADD COLUMN delivery_comment TEXT NULL AFTER received_image');
    $pdo->exec("CREATE TABLE IF NOT EXISTS mt_delivery_challan_comments (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, challan_id INT UNSIGNED NOT NULL,
        is_delivered TINYINT(1) NOT NULL DEFAULT 0, comment TEXT NULL, image_path VARCHAR(255) NULL,
        created_by INT UNSIGNED NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_delivery_challan_comments (challan_id,id),
        CONSTRAINT fk_delivery_challan_comments_challan FOREIGN KEY (challan_id) REFERENCES mt_delivery_challans(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS mt_bills (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        bill_number VARCHAR(40) NULL,
        subject VARCHAR(255) NULL,
        reference_number VARCHAR(40) NULL,
        company_id INT UNSIGNED NULL,
        client_id INT UNSIGNED NULL,
        total_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
        vat_included TINYINT(1) NOT NULL DEFAULT 0,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_mt_bills_company_number (company_id,bill_number),
        KEY idx_mt_bills_company (company_id),
        KEY idx_mt_bills_client (client_id),
        CONSTRAINT fk_mt_bills_company FOREIGN KEY (company_id) REFERENCES companies(id)
            ON UPDATE CASCADE ON DELETE RESTRICT,
        CONSTRAINT fk_mt_bills_client FOREIGN KEY (client_id) REFERENCES customers(id)
            ON UPDATE CASCADE ON DELETE RESTRICT
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $billCompanyColumn = $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mt_bills' AND COLUMN_NAME = 'company_id'")->fetchColumn();
    if (!(int)$billCompanyColumn) $pdo->exec('ALTER TABLE mt_bills ADD COLUMN company_id INT UNSIGNED NULL AFTER bill_number');
    $billClientNullable = $pdo->query("SELECT IS_NULLABLE FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mt_bills' AND COLUMN_NAME = 'client_id'")->fetchColumn();
    if ($billClientNullable === 'NO') $pdo->exec('ALTER TABLE mt_bills MODIFY client_id INT UNSIGNED NULL');
    $billCompanyIndex = $pdo->query("SELECT COUNT(*) FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mt_bills' AND INDEX_NAME = 'idx_mt_bills_company'")->fetchColumn();
    if (!(int)$billCompanyIndex) $pdo->exec('ALTER TABLE mt_bills ADD KEY idx_mt_bills_company (company_id)');
    $billCompanyForeignKey = $pdo->query("SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mt_bills' AND CONSTRAINT_NAME = 'fk_mt_bills_company'")->fetchColumn();
    if (!(int)$billCompanyForeignKey) $pdo->exec('ALTER TABLE mt_bills ADD CONSTRAINT fk_mt_bills_company FOREIGN KEY (company_id) REFERENCES companies(id) ON UPDATE CASCADE ON DELETE RESTRICT');

    $pdo->exec("CREATE TABLE IF NOT EXISTS mt_bill_items (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        bill_id INT UNSIGNED NOT NULL,
        task_order_id INT UNSIGNED NOT NULL,
        task_order_item_id INT UNSIGNED NOT NULL,
        serial_no INT UNSIGNED NOT NULL,
        item_name VARCHAR(190) NOT NULL,
        item_description TEXT NULL,
        size_text VARCHAR(100) NULL,
        quantity DECIMAL(12,3) NOT NULL,
        unit VARCHAR(40) NOT NULL,
        total_units DECIMAL(12,3) NOT NULL,
        unit_rate DECIMAL(12,2) NOT NULL,
        line_total DECIMAL(14,2) NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_mt_bill_item_source (bill_id, task_order_item_id),
        KEY idx_mt_bill_items_task_order (task_order_id),
        KEY idx_mt_bill_items_task_order_line (task_order_item_id),
        CONSTRAINT fk_mt_bill_items_bill FOREIGN KEY (bill_id) REFERENCES mt_bills(id)
            ON UPDATE CASCADE ON DELETE CASCADE,
        CONSTRAINT fk_mt_bill_items_task_order FOREIGN KEY (task_order_id) REFERENCES mt_task_orders(id)
            ON UPDATE CASCADE ON DELETE RESTRICT,
        CONSTRAINT fk_mt_bill_items_task_order_line FOREIGN KEY (task_order_item_id) REFERENCES mt_task_order_items(id)
            ON UPDATE CASCADE ON DELETE RESTRICT
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $billItemSourceNullable = $pdo->query("SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mt_bill_items' AND COLUMN_NAME='task_order_item_id'")->fetchColumn();
    if ($billItemSourceNullable === 'NO') $pdo->exec('ALTER TABLE mt_bill_items MODIFY task_order_item_id INT UNSIGNED NULL');

    $pdo->exec("CREATE TABLE IF NOT EXISTS mt_requisitions (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        requisition_number VARCHAR(40) NULL,
        task_order_id INT UNSIGNED NOT NULL,
        reference_scope ENUM('all_items','selected_items') NOT NULL DEFAULT 'all_items',
        note TEXT NULL,
        total_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
        created_by INT UNSIGNED NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_mt_requisition_number (requisition_number),
        KEY idx_mt_requisition_task_order (task_order_id,created_at,id),
        KEY idx_mt_requisition_owner (created_by,created_at,id),
        CONSTRAINT fk_mt_requisition_task_order FOREIGN KEY (task_order_id) REFERENCES mt_task_orders(id)
            ON UPDATE CASCADE ON DELETE RESTRICT
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS mt_requisition_materials (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        item_name VARCHAR(190) NOT NULL,
        description TEXT NULL,
        description_key CHAR(64) NOT NULL DEFAULT '',
        unit VARCHAR(60) NOT NULL DEFAULT 'Pcs',
        current_price DECIMAL(12,2) NOT NULL DEFAULT 0.00,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        created_by INT UNSIGNED NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_mt_requisition_material_owner_name_unit_desc (created_by,item_name,unit,description_key),
        KEY idx_mt_requisition_material_active (is_active,item_name),
        KEY idx_mt_requisition_material_owner (created_by,is_active,item_name)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    ensureRequisitionMaterialVariantSchema($pdo);

    $pdo->exec("CREATE TABLE IF NOT EXISTS mt_requisition_material_price_history (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        material_id INT UNSIGNED NOT NULL,
        old_price DECIMAL(12,2) NULL,
        new_price DECIMAL(12,2) NOT NULL,
        effective_at DATETIME NOT NULL,
        source ENUM('initial','manual','requisition') NOT NULL DEFAULT 'manual',
        requisition_id INT UNSIGNED NULL,
        changed_by INT UNSIGNED NOT NULL,
        note VARCHAR(500) NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_mt_material_price_history (material_id,effective_at,id),
        KEY idx_mt_material_price_requisition (requisition_id),
        CONSTRAINT fk_mt_material_price_material FOREIGN KEY (material_id) REFERENCES mt_requisition_materials(id)
            ON UPDATE CASCADE ON DELETE CASCADE,
        CONSTRAINT fk_mt_material_price_requisition FOREIGN KEY (requisition_id) REFERENCES mt_requisitions(id)
            ON UPDATE CASCADE ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $historyUnitCheck = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mt_requisition_material_price_history' AND COLUMN_NAME='unit'");
    $historyUnitCheck->execute();
    if (!(int)$historyUnitCheck->fetchColumn()) $pdo->exec('ALTER TABLE mt_requisition_material_price_history ADD COLUMN unit VARCHAR(60) NULL AFTER new_price');

    $pdo->exec("CREATE TABLE IF NOT EXISTS mt_requisition_task_order_items (
        requisition_id INT UNSIGNED NOT NULL,
        task_order_item_id INT UNSIGNED NOT NULL,
        item_serial_no INT UNSIGNED NULL,
        item_name_snapshot VARCHAR(190) NULL,
        item_description_snapshot TEXT NULL,
        size_text_snapshot VARCHAR(100) NULL,
        quantity_snapshot DECIMAL(12,3) NULL,
        unit_snapshot VARCHAR(40) NULL,
        PRIMARY KEY (requisition_id,task_order_item_id),
        KEY idx_mt_requisition_to_item (task_order_item_id),
        CONSTRAINT fk_mt_requisition_item_requisition FOREIGN KEY (requisition_id) REFERENCES mt_requisitions(id)
            ON UPDATE CASCADE ON DELETE CASCADE,
        CONSTRAINT fk_mt_requisition_item_to_item FOREIGN KEY (task_order_item_id) REFERENCES mt_task_order_items(id)
            ON UPDATE CASCADE ON DELETE RESTRICT
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $requisitionItemColumns = [
        'item_serial_no' => 'INT UNSIGNED NULL',
        'item_name_snapshot' => 'VARCHAR(190) NULL',
        'item_description_snapshot' => 'TEXT NULL',
        'size_text_snapshot' => 'VARCHAR(100) NULL',
        'quantity_snapshot' => 'DECIMAL(12,3) NULL',
        'unit_snapshot' => 'VARCHAR(40) NULL',
    ];
    $requisitionColumnCheck = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=\'mt_requisition_task_order_items\' AND COLUMN_NAME=:column');
    foreach ($requisitionItemColumns as $column => $definition) {
        $requisitionColumnCheck->execute(['column'=>$column]);
        if (!(int)$requisitionColumnCheck->fetchColumn()) $pdo->exec("ALTER TABLE mt_requisition_task_order_items ADD COLUMN `$column` $definition");
    }

    $pdo->exec("CREATE TABLE IF NOT EXISTS mt_requisition_lines (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        requisition_id INT UNSIGNED NOT NULL,
        task_order_item_id INT UNSIGNED NULL,
        material_id INT UNSIGNED NULL,
        serial_no INT UNSIGNED NOT NULL,
        cost_type ENUM('Material','Labor','Transport','Other') NOT NULL DEFAULT 'Material',
        item_name VARCHAR(190) NOT NULL,
        description TEXT NULL,
        size_text VARCHAR(100) NULL,
        quantity DECIMAL(12,3) NOT NULL DEFAULT 0,
        total_units DECIMAL(12,3) NOT NULL DEFAULT 0,
        unit VARCHAR(60) NOT NULL,
        unit_price DECIMAL(12,2) NOT NULL DEFAULT 0.00,
        line_total DECIMAL(14,2) NOT NULL DEFAULT 0.00,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_mt_requisition_lines_requisition (requisition_id,serial_no,id),
        KEY idx_mt_requisition_lines_to_item (task_order_item_id),
        KEY idx_mt_requisition_lines_material (material_id),
        CONSTRAINT fk_mt_requisition_line_requisition FOREIGN KEY (requisition_id) REFERENCES mt_requisitions(id)
            ON UPDATE CASCADE ON DELETE CASCADE,
        CONSTRAINT fk_mt_requisition_line_to_item FOREIGN KEY (task_order_item_id) REFERENCES mt_task_order_items(id)
            ON UPDATE CASCADE ON DELETE SET NULL,
        CONSTRAINT fk_mt_requisition_line_material FOREIGN KEY (material_id) REFERENCES mt_requisition_materials(id)
            ON UPDATE CASCADE ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $requisitionLineColumns = [
        'size_text' => 'VARCHAR(100) NULL AFTER description',
        'total_units' => 'DECIMAL(12,3) NOT NULL DEFAULT 0 AFTER quantity',
        'material_id' => 'INT UNSIGNED NULL AFTER task_order_item_id',
    ];
    $requisitionLineColumnCheck = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=\'mt_requisition_lines\' AND COLUMN_NAME=:column');
    foreach ($requisitionLineColumns as $column => $definition) {
        $requisitionLineColumnCheck->execute(['column'=>$column]);
        if (!(int)$requisitionLineColumnCheck->fetchColumn()) $pdo->exec("ALTER TABLE mt_requisition_lines ADD COLUMN `$column` $definition");
    }
    $requisitionMaterialIndexCheck = $pdo->prepare('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=\'mt_requisition_lines\' AND INDEX_NAME=\'idx_mt_requisition_lines_material\'');
    $requisitionMaterialIndexCheck->execute();
    if (!(int)$requisitionMaterialIndexCheck->fetchColumn()) $pdo->exec('ALTER TABLE mt_requisition_lines ADD KEY idx_mt_requisition_lines_material (material_id)');
    $requisitionMaterialFkCheck = $pdo->prepare('SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME=\'mt_requisition_lines\' AND CONSTRAINT_NAME=\'fk_mt_requisition_line_material\'');
    $requisitionMaterialFkCheck->execute();
    if (!(int)$requisitionMaterialFkCheck->fetchColumn()) $pdo->exec('ALTER TABLE mt_requisition_lines ADD CONSTRAINT fk_mt_requisition_line_material FOREIGN KEY (material_id) REFERENCES mt_requisition_materials(id) ON UPDATE CASCADE ON DELETE SET NULL');

    $requisitionLineSizeCheck = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=\'mt_requisition_lines\' AND COLUMN_NAME=\'size_text\'');
    $requisitionLineSizeCheck->execute();
    if (!(int)$requisitionLineSizeCheck->fetchColumn()) $pdo->exec('ALTER TABLE mt_requisition_lines ADD COLUMN size_text VARCHAR(100) NULL AFTER description');

    // Older bills did not store the client on the bill record; recover it from the first linked Task Order.
    $pdo->exec("UPDATE mt_bills b
        INNER JOIN (SELECT bill_id,MIN(id) AS first_item_id FROM mt_bill_items GROUP BY bill_id) first_item
            ON first_item.bill_id=b.id
        INNER JOIN mt_bill_items bi ON bi.id=first_item.first_item_id
        INNER JOIN mt_task_orders task_order ON task_order.id=bi.task_order_id
        SET b.client_id=task_order.client_id
        WHERE b.client_id IS NULL");

    $pdo->exec("CREATE TABLE IF NOT EXISTS mt_bill_status_updates (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        bill_id INT UNSIGNED NOT NULL,
        status_code VARCHAR(40) NOT NULL DEFAULT 'Unpaid',
        received_amount DECIMAL(14,2) NOT NULL DEFAULT 0.00,
        settled_short TINYINT(1) NOT NULL DEFAULT 0,
        follow_up_at DATE NULL,
        note TEXT NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_mt_bill_status_bill (bill_id, id),
        CONSTRAINT fk_mt_bill_status_bill FOREIGN KEY (bill_id) REFERENCES mt_bills(id)
            ON UPDATE CASCADE ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $settledShortColumn = $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mt_bill_status_updates' AND COLUMN_NAME = 'settled_short'")->fetchColumn();
    if (!(int)$settledShortColumn) $pdo->exec('ALTER TABLE mt_bill_status_updates ADD COLUMN settled_short TINYINT(1) NOT NULL DEFAULT 0 AFTER received_amount');

    $pdo->exec("CREATE TABLE IF NOT EXISTS mt_money_receipts (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        receipt_number VARCHAR(40) NULL,
        client_id INT UNSIGNED NOT NULL,
        company_id INT UNSIGNED NULL,
        amount_total DECIMAL(14,2) NOT NULL,
        payment_method VARCHAR(60) NOT NULL,
        payment_date DATE NOT NULL,
        note TEXT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_mt_money_receipts_number (receipt_number),
        KEY idx_mt_money_receipts_client_date (client_id,payment_date,id),
        CONSTRAINT fk_mt_money_receipts_client FOREIGN KEY (client_id) REFERENCES customers(id)
            ON UPDATE CASCADE ON DELETE RESTRICT,
        CONSTRAINT fk_mt_money_receipts_company FOREIGN KEY (company_id) REFERENCES companies(id)
            ON UPDATE CASCADE ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $receiptColumns = $pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mt_money_receipts'")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('deleted_at', $receiptColumns, true)) $pdo->exec('ALTER TABLE mt_money_receipts ADD COLUMN deleted_at DATETIME NULL AFTER created_at');
    if (!in_array('deleted_by', $receiptColumns, true)) $pdo->exec('ALTER TABLE mt_money_receipts ADD COLUMN deleted_by INT UNSIGNED NULL AFTER deleted_at');
    if (!in_array('delete_reason', $receiptColumns, true)) $pdo->exec('ALTER TABLE mt_money_receipts ADD COLUMN delete_reason TEXT NULL AFTER deleted_by');

    $pdo->exec("CREATE TABLE IF NOT EXISTS mt_bill_discounts (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        bill_id INT UNSIGNED NOT NULL,
        discount_amount DECIMAL(14,2) NOT NULL,
        discount_date DATE NOT NULL,
        note TEXT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_mt_bill_discounts_bill_date (bill_id,discount_date,id),
        CONSTRAINT fk_mt_bill_discounts_bill FOREIGN KEY (bill_id) REFERENCES mt_bills(id)
            ON UPDATE CASCADE ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS mt_bill_payments (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        bill_id INT UNSIGNED NOT NULL,
        payment_amount DECIMAL(14,2) NOT NULL,
        payment_date DATETIME NOT NULL,
        note TEXT NULL,
        receipt_id INT UNSIGNED NULL,
        payment_method VARCHAR(60) NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_mt_bill_payments_bill (bill_id, payment_date, id),
        KEY idx_mt_bill_payments_date (payment_date),
        CONSTRAINT fk_mt_bill_payments_bill FOREIGN KEY (bill_id) REFERENCES mt_bills(id)
            ON UPDATE CASCADE ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS mt_money_receipt_payment_archive (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        payment_id INT UNSIGNED NOT NULL,
        receipt_id INT UNSIGNED NOT NULL,
        bill_id INT UNSIGNED NOT NULL,
        bill_number VARCHAR(40) NULL,
        payment_amount DECIMAL(14,2) NOT NULL,
        payment_date DATETIME NOT NULL,
        payment_method VARCHAR(60) NULL,
        payment_note TEXT NULL,
        archived_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_mt_receipt_archive_payment (payment_id),
        KEY idx_mt_receipt_archive_receipt (receipt_id,id),
        KEY idx_mt_receipt_archive_bill (bill_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $paymentColumns = $pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mt_bill_payments'")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('receipt_id', $paymentColumns, true)) $pdo->exec('ALTER TABLE mt_bill_payments ADD COLUMN receipt_id INT UNSIGNED NULL AFTER note');
    if (!in_array('payment_method', $paymentColumns, true)) $pdo->exec('ALTER TABLE mt_bill_payments ADD COLUMN payment_method VARCHAR(60) NULL AFTER receipt_id');
    $receiptForeignKey = $pdo->query("SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mt_bill_payments' AND CONSTRAINT_NAME='fk_mt_bill_payments_receipt'")->fetchColumn();
    if (!(int)$receiptForeignKey) $pdo->exec('ALTER TABLE mt_bill_payments ADD CONSTRAINT fk_mt_bill_payments_receipt FOREIGN KEY (receipt_id) REFERENCES mt_money_receipts(id) ON UPDATE CASCADE ON DELETE SET NULL');

    // Preserve balances entered before individual payment transactions were tracked.
    $pdo->exec("INSERT INTO mt_bill_payments (bill_id,payment_amount,payment_date,note)
        SELECT status.bill_id,status.received_amount,status.created_at,'Opening balance from previous payment status'
        FROM mt_bill_status_updates status
        INNER JOIN (SELECT bill_id,MAX(id) AS latest_id FROM mt_bill_status_updates GROUP BY bill_id) latest
            ON latest.latest_id=status.id
        WHERE status.received_amount>0
          AND NOT EXISTS (SELECT 1 FROM mt_bill_payments payment WHERE payment.bill_id=status.bill_id)");
    $pdo->exec("INSERT INTO mt_bill_discounts (bill_id,discount_amount,discount_date,note)
        SELECT status.bill_id,GREATEST(b.total_amount-status.received_amount,0),DATE(status.created_at),status.note
        FROM mt_bill_status_updates status
        INNER JOIN (SELECT bill_id,MAX(id) AS latest_id FROM mt_bill_status_updates GROUP BY bill_id) latest
            ON latest.latest_id=status.id
        INNER JOIN mt_bills b ON b.id=status.bill_id
        WHERE (status.status_code='Paid Short' OR status.settled_short=1) AND b.total_amount>status.received_amount
          AND NOT EXISTS (SELECT 1 FROM mt_bill_discounts discount WHERE discount.bill_id=status.bill_id)");
    $pdo->exec("UPDATE mt_bill_status_updates current_status
        INNER JOIN (SELECT bill_id,MAX(id) AS latest_id FROM mt_bill_status_updates GROUP BY bill_id) latest
            ON latest.latest_id=current_status.id
        SET current_status.settled_short=1
        WHERE current_status.status_code='Paid Short'");

    // Earlier receipt deletion only marked receipts as deleted. Archive and reverse those payments once.
    $pdo->exec("CREATE TABLE IF NOT EXISTS mt_schema_migrations (
        migration_key VARCHAR(100) NOT NULL PRIMARY KEY,
        completed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $deletedReceiptMigration=$pdo->prepare('SELECT 1 FROM mt_schema_migrations WHERE migration_key=:key LIMIT 1');
    $deletedReceiptMigration->execute(['key'=>'deleted_receipt_payment_reversal_v1']);
    if(!$deletedReceiptMigration->fetchColumn()){
        $pdo->beginTransaction();
        try{
        $pdo->exec("INSERT IGNORE INTO mt_money_receipt_payment_archive (payment_id,receipt_id,bill_id,bill_number,payment_amount,payment_date,payment_method,payment_note)
            SELECT p.id,p.receipt_id,p.bill_id,b.bill_number,p.payment_amount,p.payment_date,p.payment_method,p.note
            FROM mt_bill_payments p
            INNER JOIN mt_money_receipts r ON r.id=p.receipt_id
            INNER JOIN mt_bills b ON b.id=p.bill_id
            WHERE r.deleted_at IS NOT NULL");
        $affectedBillIds=$pdo->query("SELECT DISTINCT p.bill_id FROM mt_bill_payments p INNER JOIN mt_money_receipts r ON r.id=p.receipt_id WHERE r.deleted_at IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN);
        $pdo->exec('DELETE p FROM mt_bill_payments p INNER JOIN mt_money_receipts r ON r.id=p.receipt_id WHERE r.deleted_at IS NOT NULL');
        foreach($affectedBillIds as $affectedBillId){
            $financialQuery=$pdo->prepare("SELECT b.total_amount,
                    COALESCE((SELECT SUM(payment_amount) FROM mt_bill_payments WHERE bill_id=b.id),0) AS received,
                    COALESCE((SELECT SUM(discount_amount) FROM mt_bill_discounts WHERE bill_id=b.id),0) AS discounted,
                    (SELECT status_code FROM mt_bill_status_updates WHERE bill_id=b.id ORDER BY id DESC LIMIT 1) AS old_status
                FROM mt_bills b WHERE b.id=:id");
            $financialQuery->execute(['id'=>(int)$affectedBillId]);$financial=$financialQuery->fetch();
            if(!$financial||$financial['old_status']==='Deleted')continue;
            $credited=(float)$financial['received']+(float)$financial['discounted'];
            $status=$credited+0.001>=(float)$financial['total_amount']&&(float)$financial['total_amount']>0?'Paid':(($financial['old_status']==='Issue')?'Issue':($credited>0?'Partially Paid':'Due'));
            $pdo->prepare('INSERT INTO mt_bill_status_updates (bill_id,status_code,received_amount,settled_short,note) VALUES (:bill_id,:status,:received,0,:note)')
                ->execute(['bill_id'=>(int)$affectedBillId,'status'=>$status,'received'=>number_format((float)$financial['received'],2,'.',''),'note'=>'Payment recalculated after deleting a money receipt.']);
        }
        $pdo->prepare('INSERT INTO mt_schema_migrations (migration_key) VALUES (:key)')->execute(['key'=>'deleted_receipt_payment_reversal_v1']);
            $pdo->commit();
        }catch(Throwable $error){if($pdo->inTransaction())$pdo->rollBack();throw $error;}
    }
    $pdo->exec("UPDATE mt_requisition_material_price_history h INNER JOIN mt_requisition_materials mat ON mat.id=h.material_id SET h.unit=COALESCE((SELECT line.unit FROM mt_requisition_lines line WHERE line.material_id=h.material_id AND line.requisition_id=h.requisition_id ORDER BY line.id LIMIT 1),mat.unit) WHERE h.unit IS NULL");
    ensureEmployeeWorkSchema($pdo);
    $pdo->prepare('INSERT INTO mt_schema_migrations (migration_key) VALUES (:key)')->execute(['key'=>$markerKey]);
    $pdo->query("SELECT RELEASE_LOCK('mt_project_schema_bootstrap')");
}

function ensureBillNumberSchema(PDO $pdo): void
{
    $table = $pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mt_bills'");
    $table->execute();
    if (!(int)$table->fetchColumn()) return;

    $migration = $pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mt_schema_migrations'");
    $migration->execute();
    if ((int)$migration->fetchColumn()) {
        $done = $pdo->prepare('SELECT 1 FROM mt_schema_migrations WHERE migration_key=:key LIMIT 1');
        $done->execute(['key'=>'bill_reference_number_company_scope_v2']);
        if ($done->fetchColumn()) return;
    }

    $companyColumn = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mt_bills' AND COLUMN_NAME='company_id'");
    $companyColumn->execute();
    if (!(int)$companyColumn->fetchColumn()) $pdo->exec('ALTER TABLE mt_bills ADD COLUMN company_id INT UNSIGNED NULL AFTER bill_number');

    $column = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mt_bills' AND COLUMN_NAME='reference_number'");
    $column->execute();
    if (!(int)$column->fetchColumn()) $pdo->exec('ALTER TABLE mt_bills ADD COLUMN reference_number VARCHAR(40) NULL AFTER bill_number');

    $subjectColumn = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mt_bills' AND COLUMN_NAME='subject'");
    $subjectColumn->execute();
    if (!(int)$subjectColumn->fetchColumn()) $pdo->exec('ALTER TABLE mt_bills ADD COLUMN subject VARCHAR(255) NULL AFTER bill_number');

    // Preserve existing bill numbers and record them as their legacy references.
    $pdo->exec("UPDATE mt_bills SET reference_number=bill_number WHERE reference_number IS NULL OR reference_number=''");
    $pdo->exec("UPDATE mt_bills SET reference_number=CONCAT('#',LPAD(SUBSTRING(reference_number,6),4,'0')) WHERE reference_number LIKE 'BILL-%'");

    $oldIndex = $pdo->prepare("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mt_bills' AND INDEX_NAME='uq_mt_bills_number'");
    $oldIndex->execute();
    if ((int)$oldIndex->fetchColumn()) $pdo->exec('ALTER TABLE mt_bills DROP INDEX uq_mt_bills_number');

    $newIndex = $pdo->prepare("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mt_bills' AND INDEX_NAME='uq_mt_bills_company_number'");
    $newIndex->execute();
    if (!(int)$newIndex->fetchColumn()) $pdo->exec('ALTER TABLE mt_bills ADD UNIQUE KEY uq_mt_bills_company_number (company_id,bill_number)');

    $pdo->prepare('INSERT IGNORE INTO mt_schema_migrations (migration_key) VALUES (:key)')->execute(['key'=>'bill_reference_number_company_scope_v2']);
}



function ensureSchema(PDO $pdo): void
{
    ensureCoreSchema($pdo);
    ensureBillPoNumberSchema($pdo);
    ensureBillDateSchema($pdo);
    ensureBillSignatorySchema($pdo);
    ensureDeliveryChallanSignatorySchema($pdo);
    $marker = $pdo->prepare('SELECT 1 FROM mt_schema_migrations WHERE migration_key=?');
    $marker->execute(['company_receiving_methods_v1']);
    if ($marker->fetchColumn()) return;
    $pdo->exec("CREATE TABLE IF NOT EXISTS mt_company_receiving_methods (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        label VARCHAR(190) NOT NULL,
        method_type VARCHAR(20) NOT NULL,
        account_name VARCHAR(190) NOT NULL DEFAULT '',
        account_number VARCHAR(100) NOT NULL DEFAULT '',
        bank_name VARCHAR(190) NOT NULL DEFAULT '',
        branch VARCHAR(190) NOT NULL DEFAULT '',
        routing_number VARCHAR(100) NOT NULL DEFAULT '',
        wallet_provider VARCHAR(100) NOT NULL DEFAULT '',
        instructions TEXT NOT NULL,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS mt_company_receiving_method_companies (
        method_id INT UNSIGNED NOT NULL,
        company_id INT UNSIGNED NOT NULL,
        PRIMARY KEY (method_id,company_id),
        KEY idx_receiving_company (company_id),
        CONSTRAINT fk_receiving_method FOREIGN KEY (method_id) REFERENCES mt_company_receiving_methods(id) ON DELETE CASCADE,
        CONSTRAINT fk_receiving_company FOREIGN KEY (company_id) REFERENCES companies(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->prepare('INSERT IGNORE INTO mt_schema_migrations (migration_key) VALUES (?)')->execute(['company_receiving_methods_v1']);
}


function ensureBillPoNumberSchema(PDO $pdo): void
{
    $marker=$pdo->prepare('SELECT 1 FROM mt_schema_migrations WHERE migration_key=?');
    $marker->execute(['bill_po_number_v1']);
    if($marker->fetchColumn())return;
    $lock=$pdo->query("SELECT GET_LOCK('mt_bill_po_number_v1',30)")->fetchColumn();
    if((int)$lock!==1)throw new RuntimeException('Could not acquire bill PO number migration lock.');
    try {
        $marker->execute(['bill_po_number_v1']);
        if($marker->fetchColumn())return;
        $column=$pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mt_bills' AND COLUMN_NAME='po_number'")->fetchColumn();
        if(!(int)$column)$pdo->exec('ALTER TABLE mt_bills ADD COLUMN po_number VARCHAR(100) NULL AFTER bill_number');
        $pdo->prepare('INSERT IGNORE INTO mt_schema_migrations (migration_key) VALUES (?)')->execute(['bill_po_number_v1']);
    } finally { $pdo->query("SELECT RELEASE_LOCK('mt_bill_po_number_v1')"); }
}

function ensureBillDateSchema(PDO $pdo): void
{
    $marker=$pdo->prepare('SELECT 1 FROM mt_schema_migrations WHERE migration_key=?');
    $marker->execute(['bill_date_v1']);
    if($marker->fetchColumn())return;
    $lock=$pdo->query("SELECT GET_LOCK('mt_bill_date_v1',30)")->fetchColumn();
    if((int)$lock!==1)throw new RuntimeException('Could not acquire bill date migration lock.');
    try {
        $marker->execute(['bill_date_v1']);
        if($marker->fetchColumn())return;
        $column=$pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mt_bills' AND COLUMN_NAME='bill_date'")->fetchColumn();
        if(!(int)$column)$pdo->exec('ALTER TABLE mt_bills ADD COLUMN bill_date DATE NULL AFTER po_number');
        $pdo->prepare('INSERT IGNORE INTO mt_schema_migrations (migration_key) VALUES (?)')->execute(['bill_date_v1']);
    } finally { $pdo->query("SELECT RELEASE_LOCK('mt_bill_date_v1')"); }
}

function ensureBillSignatorySchema(PDO $pdo): void
{
    $marker=$pdo->prepare('SELECT 1 FROM mt_schema_migrations WHERE migration_key=?');
    $marker->execute(['bill_signatories_v1']);
    if($marker->fetchColumn())return;
    if((int)$pdo->query("SELECT GET_LOCK('mt_bill_signatories_v1',30)")->fetchColumn()!==1)throw new RuntimeException('Could not acquire bill signatory migration lock.');
    try {
        $marker->execute(['bill_signatories_v1']);if($marker->fetchColumn())return;
        $column=$pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='employees' AND COLUMN_NAME='designation'")->fetchColumn();
        if(!(int)$column)$pdo->exec('ALTER TABLE employees ADD COLUMN designation VARCHAR(120) NULL AFTER employee_name');
        $pdo->exec("CREATE TABLE IF NOT EXISTS mt_bill_signatories (
            bill_id INT UNSIGNED NOT NULL PRIMARY KEY,
            prepared_employee_id INT UNSIGNED NULL,
            checked_employee_id INT UNSIGNED NULL,
            CONSTRAINT fk_bill_signatory_bill FOREIGN KEY (bill_id) REFERENCES mt_bills(id) ON DELETE CASCADE ON UPDATE CASCADE,
            CONSTRAINT fk_bill_signatory_prepared FOREIGN KEY (prepared_employee_id) REFERENCES employees(id) ON DELETE SET NULL ON UPDATE CASCADE,
            CONSTRAINT fk_bill_signatory_checked FOREIGN KEY (checked_employee_id) REFERENCES employees(id) ON DELETE SET NULL ON UPDATE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->prepare('INSERT IGNORE INTO mt_schema_migrations (migration_key) VALUES (?)')->execute(['bill_signatories_v1']);
    } finally { $pdo->query("SELECT RELEASE_LOCK('mt_bill_signatories_v1')"); }
}

function ensureDeliveryChallanSignatorySchema(PDO $pdo): void
{
    $marker=$pdo->prepare('SELECT 1 FROM mt_schema_migrations WHERE migration_key=?');
    $marker->execute(['delivery_challan_signatories_v1']);
    if($marker->fetchColumn())return;
    if((int)$pdo->query("SELECT GET_LOCK('mt_dc_signatories_v1',30)")->fetchColumn()!==1)
        throw new RuntimeException('Could not acquire delivery signatory migration lock.');
    try {
        $marker->execute(['delivery_challan_signatories_v1']);if($marker->fetchColumn())return;
        $pdo->exec("CREATE TABLE IF NOT EXISTS mt_delivery_challan_signatories (
            challan_id INT UNSIGNED NOT NULL PRIMARY KEY,
            prepared_employee_id INT UNSIGNED NULL,
            delivered_employee_id INT UNSIGNED NULL,
            CONSTRAINT fk_dc_sign_challan FOREIGN KEY (challan_id) REFERENCES mt_delivery_challans(id) ON DELETE CASCADE ON UPDATE CASCADE,
            CONSTRAINT fk_dc_sign_prepared FOREIGN KEY (prepared_employee_id) REFERENCES employees(id) ON DELETE SET NULL ON UPDATE CASCADE,
            CONSTRAINT fk_dc_sign_delivered FOREIGN KEY (delivered_employee_id) REFERENCES employees(id) ON DELETE SET NULL ON UPDATE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->prepare('INSERT IGNORE INTO mt_schema_migrations (migration_key) VALUES (?)')->execute(['delivery_challan_signatories_v1']);
    } finally { $pdo->query("SELECT RELEASE_LOCK('mt_dc_signatories_v1')"); }
}
