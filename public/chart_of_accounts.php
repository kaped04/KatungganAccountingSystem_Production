<?php
require_once __DIR__ . '/../app/database.php';
require_once __DIR__ . '/../app/auth.php';
require_once __DIR__ . '/../app/permissions.php';
require_once __DIR__ . '/../app/purchase_inventory.php';
require_once __DIR__ . '/../app/general_ledger.php';

$user = auth_require_login($pdo);
auth_require_permission($pdo, 'Chart of Accounts', 'view');
$isItSuperAdmin = auth_is_it_super_admin($pdo, $user);

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $params = $_GET;
    $params['tab'] = 'chart-of-accounts';
    header('Location: general_ledger.php?' . http_build_query($params));
    exit;
}
$csrf = auth_csrf_token();
$message = '';
$error = '';
$canAdd = $isItSuperAdmin || auth_user_can($pdo, 'Chart of Accounts', 'add');
$canEdit = $isItSuperAdmin || auth_user_can($pdo, 'Chart of Accounts', 'edit');
$canExport = auth_user_can($pdo, 'Chart of Accounts', 'export');
$types = ['Asset','Liability','Equity','Revenue','Expense'];
$groups = ['Balance Sheet','Revenue','COS','OPEX','Equity'];
$normalByType = ['Asset'=>'Debit','Expense'=>'Debit','Liability'=>'Credit','Equity'=>'Credit','Revenue'=>'Credit'];
$groupByType = ['Asset'=>'Balance Sheet','Liability'=>'Balance Sheet','Equity'=>'Equity','Revenue'=>'Revenue'];
$groupByType['Expense'] = ['COS','OPEX'];

try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        auth_verify_csrf();
        $action = (string)($_POST['action'] ?? '');
        if ($action === 'add_account') {
            if (!$isItSuperAdmin) auth_require_permission($pdo, 'Chart of Accounts', 'add');
            $code = trim((string)($_POST['account_code'] ?? ''));
            $name = trim((string)($_POST['account_name'] ?? ''));
            $type = (string)($_POST['account_type'] ?? '');
            $group = (string)($_POST['report_group'] ?? '');
            $normal = (string)($_POST['normal_balance'] ?? '');
            $parent = filter_var($_POST['parent_account_id'] ?? '', FILTER_VALIDATE_INT) ?: null;
            $description = trim((string)($_POST['description'] ?? ''));
            $validGroup = $type === 'Expense' ? in_array($group, ['COS','OPEX'], true) : ($group === ($groupByType[$type] ?? null));
            if (!preg_match('/^[A-Za-z0-9.-]{1,20}$/', $code) || $name === '' || !in_array($type,$types,true) || !$validGroup || $normal !== ($normalByType[$type] ?? null)) throw new RuntimeException('Enter a valid account code, name, type, report group, and normal balance.');
            if ($parent) { $q=$pdo->prepare('SELECT id FROM chart_of_accounts WHERE id=?'); $q->execute([$parent]); if(!$q->fetchColumn()) throw new RuntimeException('Choose an existing parent account.'); }
            $pdo->beginTransaction();
            $q=$pdo->prepare('INSERT INTO chart_of_accounts(account_code,account_name,account_type,report_group,normal_balance,parent_account_id,description,is_active,is_system) VALUES(?,?,?,?,?,?,?,1,0)');
            $q->execute([$code,$name,$type,$group,$normal,$parent,$description?:null]);
            $id=(int)$pdo->lastInsertId();
            pi_audit($pdo,'Add Chart Account','chart_of_accounts',$id,['account_code'=>$code,'account_name'=>$name],gl_actor($user));
            $pdo->commit();
            $message='Account added.';
        } elseif ($action === 'edit_account') {
            if (!$isItSuperAdmin) auth_require_permission($pdo, 'Chart of Accounts', 'edit');
            $id=filter_var($_POST['account_id']??null,FILTER_VALIDATE_INT);
            if(!$id) throw new RuntimeException('Choose a valid account.');
            $pdo->beginTransaction();
            $q=$pdo->prepare('SELECT * FROM chart_of_accounts WHERE id=? FOR UPDATE'); $q->execute([$id]); $old=$q->fetch(PDO::FETCH_ASSOC);
            if(!$old) throw new RuntimeException('Account not found.');
            $code=trim((string)($_POST['account_code']??'')); $name=trim((string)($_POST['account_name']??''));
            $type=(string)($_POST['account_type']??''); $group=(string)($_POST['report_group']??''); $normal=(string)($_POST['normal_balance']??'');
            $parent=filter_var($_POST['parent_account_id']??'',FILTER_VALIDATE_INT)?:null; $description=trim((string)($_POST['description']??''));
            $active=isset($_POST['is_active'])?1:0;
            $validGroup=$type==='Expense'?in_array($group,['COS','OPEX'],true):($group===($groupByType[$type]??null));
            if(!preg_match('/^[A-Za-z0-9.-]{1,20}$/',$code)||$name===''||!in_array($type,$types,true)||!$validGroup||$normal!==($normalByType[$type]??null)) throw new RuntimeException('Enter valid account details.');
            if($parent===(int)$id) throw new RuntimeException('An account cannot be its own parent.');
            if($parent){$p=$pdo->prepare('SELECT id FROM chart_of_accounts WHERE id=?');$p->execute([$parent]);if(!$p->fetchColumn())throw new RuntimeException('Choose an existing parent account.');}
            $cursor=$parent;$seen=[];$parentQuery=$pdo->prepare('SELECT parent_account_id FROM chart_of_accounts WHERE id=?');
            while($cursor){if((int)$cursor===(int)$id)throw new RuntimeException('This parent choice would create an account hierarchy cycle.');if(isset($seen[(int)$cursor]))throw new RuntimeException('The selected parent already belongs to a circular hierarchy.');$seen[(int)$cursor]=true;$parentQuery->execute([$cursor]);$cursor=$parentQuery->fetchColumn()?:null;}
            $used=$pdo->prepare("SELECT 1 FROM chart_of_accounts c WHERE c.id=? AND (EXISTS(SELECT 1 FROM journal_entry_lines l JOIN journal_entries j ON j.id=l.journal_entry_id WHERE l.account_id=c.id AND j.status='Posted') OR EXISTS(SELECT 1 FROM accounting_category_mappings m WHERE m.account_id=c.id AND m.is_active=1)) LIMIT 1");$used->execute([$id]);$hasPosted=$used->fetchColumn()!==false;
            $structuralChanged=$code!==$old['account_code']||$name!==$old['account_name']||$type!==$old['account_type']||$group!==$old['report_group']||$normal!==$old['normal_balance']||($parent?:null)!==($old['parent_account_id']?(int)$old['parent_account_id']:null);
            if($hasPosted&&$structuralChanged) throw new RuntimeException('This account is referenced by posted journal history or an active mapping. Code, name, type, report group, balance, and parent are locked; you may update its description or active status.');
            $pdo->prepare('UPDATE chart_of_accounts SET account_code=?,account_name=?,account_type=?,report_group=?,normal_balance=?,parent_account_id=?,description=?,is_active=? WHERE id=?')->execute([$code,$name,$type,$group,$normal,$parent,$description?:null,$active,$id]);
            pi_audit($pdo,'Edit Chart Account','chart_of_accounts',(int)$id,['account_code'=>$code,'active'=>$active],gl_actor($user));
            $pdo->commit();
            $message='Account updated.';
        } else throw new RuntimeException('Unsupported Chart of Accounts action.');
    }
} catch(Throwable $e) {
    if($pdo->inTransaction())$pdo->rollBack();
    $error=$e instanceof RuntimeException?$e->getMessage():'Unable to save the account. Check account code uniqueness and try again.';
    if(!($e instanceof RuntimeException))error_log('Chart of Accounts action failed: '.$e->getMessage());
}

$search=trim((string)($_GET['search']??''));$typeFilter=(string)($_GET['type']??'');$groupFilter=(string)($_GET['group']??'');$activeFilter=(string)($_GET['active']??'');
$clauses=[];$params=[];
if($search!==''){$clauses[]='(c.account_code LIKE :search OR c.account_name LIKE :search)';$params[':search']='%'.$search.'%';}
if(in_array($typeFilter,$types,true)){$clauses[]='c.account_type=:type';$params[':type']=$typeFilter;}
if(in_array($groupFilter,$groups,true)){$clauses[]='c.report_group=:report_group';$params[':report_group']=$groupFilter;}
if($activeFilter==='active')$clauses[]='c.is_active=1';elseif($activeFilter==='inactive')$clauses[]='c.is_active=0';
$filterSql=$clauses?'WHERE '.implode(' AND ',$clauses):'';
if(isset($_GET['export'])&&$_GET['export']==='csv'){
    auth_require_permission($pdo,'Chart of Accounts','export');
    $q=$pdo->prepare("SELECT c.account_code,c.account_name,c.account_type,c.report_group,c.normal_balance,p.account_name parent_name,c.is_active FROM chart_of_accounts c LEFT JOIN chart_of_accounts p ON p.id=c.parent_account_id {$filterSql} ORDER BY c.account_code");$q->execute($params);
    header('Content-Type:text/csv; charset=UTF-8');header('Content-Disposition:attachment; filename="chart-of-accounts.csv"');$out=fopen('php://output','w');fputcsv($out,['Code','Account','Type','Report Group','Normal Balance','Parent Account','Status']);while($row=$q->fetch(PDO::FETCH_ASSOC))fputcsv($out,[$row['account_code'],$row['account_name'],$row['account_type'],$row['report_group'],$row['normal_balance'],$row['parent_name'],$row['is_active']?'Active':'Inactive']);fclose($out);exit;
}
$q=$pdo->prepare("SELECT c.*,p.account_code parent_code,p.account_name parent_name,(EXISTS(SELECT 1 FROM journal_entry_lines l JOIN journal_entries j ON j.id=l.journal_entry_id WHERE l.account_id=c.id AND j.status='Posted') OR EXISTS(SELECT 1 FROM accounting_category_mappings m WHERE m.account_id=c.id AND m.is_active=1)) has_posted_history FROM chart_of_accounts c LEFT JOIN chart_of_accounts p ON p.id=c.parent_account_id {$filterSql} ORDER BY c.account_code");$q->execute($params);$accounts=$q->fetchAll(PDO::FETCH_ASSOC);
$parentAccounts=$pdo->query('SELECT id,account_code,account_name FROM chart_of_accounts ORDER BY account_code')->fetchAll(PDO::FETCH_ASSOC);
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title><?=app_page_title($pdo, 'Chart of Accounts')?></title><link rel="icon" type="image/png" href="asset/logo/logo.png?v=<?= filemtime(__DIR__ . '/asset/logo/logo.png') ?>"><link rel="stylesheet" href="css/sidebar.css?v=<?= filemtime(__DIR__ . '/css/sidebar.css') ?>"><link rel="stylesheet" href="css/collections.css?v=<?= filemtime(__DIR__ . '/css/collections.css') ?>"><link rel="stylesheet" href="css/accounting.css"></head><body><div class="page-layout"><?php require __DIR__.'/../app/sidebar.php'; ?><main class="main-content accounting-page"><?php require __DIR__.'/../app/header.php'; ?>
<header class="page-header"><div><h1 class="page-title">Chart of Accounts</h1><p class="page-description">Review account codes and report groups used by General Ledger entries.</p></div><div class="header-actions"><?php if($canExport): ?><a class="report-export-toggle" href="?<?=gl_h(http_build_query(array_merge($_GET,['export'=>'csv'])))?>" aria-label="Export Chart of Accounts as CSV" title="Export CSV"><svg aria-hidden="true" viewBox="0 0 24 24" focusable="false"><path d="M12 3v11m0 0 4-4m-4 4-4-4M5 17v3h14v-3"></path></svg></a><?php endif ?></div></header>
<?php if($message): ?><div class="notice notice-success" role="status"><?=gl_h($message)?></div><?php endif ?><?php if($error): ?><div class="notice notice-error" role="alert"><span class="validation-note"><?=gl_h($error)?></span></div><?php endif ?>
<section class="panel accounting-filter"><form method="get" class="accounting-filter-form"><label>Search<input type="search" name="search" value="<?=gl_h($search)?>" placeholder="Account code or name"></label><label>Account type<select name="type"><option value="">All types</option><?php foreach($types as $t): ?><option <?=$typeFilter===$t?'selected':''?>><?=gl_h($t)?></option><?php endforeach ?></select></label><label>Report group<select name="group"><option value="">All groups</option><?php foreach($groups as $g): ?><option <?=$groupFilter===$g?'selected':''?>><?=gl_h($g)?></option><?php endforeach ?></select></label><label>Status<select name="active"><option value="">All Status</option><option value="active" <?=$activeFilter==='active'?'selected':''?>>Active</option><option value="inactive" <?=$activeFilter==='inactive'?'selected':''?>>Inactive</option></select></label><div class="accounting-filter-actions"><button class="btn btn-primary" type="submit">Apply filters</button><a href="chart_of_accounts.php" class="btn btn-secondary">Reset</a></div></form></section>
<?php if($canAdd): ?><section class="panel accounting-section"><div class="panel-header"><div><h2 class="panel-title">Add Account</h2><p class="panel-subtitle">Choose a code that is not already in use.</p></div></div><form method="post" class="account-form"><input type="hidden" name="_auth_csrf" value="<?=gl_h($csrf)?>"><input type="hidden" name="action" value="add_account"><label>Account code<input name="account_code" required maxlength="20"></label><label>Account name<input name="account_name" required maxlength="150"></label><label>Account type<select name="account_type" required><?php foreach($types as $t): ?><option><?=gl_h($t)?></option><?php endforeach ?></select></label><label>Report group<select name="report_group" required><option>Balance Sheet</option><option>Revenue</option><option>COS</option><option>OPEX</option><option>Equity</option></select></label><label>Normal balance<select name="normal_balance" required><option>Debit</option><option>Credit</option></select></label><label>Parent account<select name="parent_account_id"><option value="">No parent</option><?php foreach($parentAccounts as $p): ?><option value="<?=$p['id']?>"><?=gl_h($p['account_code'].' · '.$p['account_name'])?></option><?php endforeach ?></select></label><label>Description<input name="description" maxlength="255"></label><button class="btn btn-primary" type="submit">Add Account</button></form></section><?php endif ?>
<section class="panel accounting-section"><div class="panel-header"><div><h2 class="panel-title">Accounts</h2><p class="panel-subtitle">Accounts referenced by posted history or active mappings cannot have their structure changed. Deactivate them instead of deleting.</p></div></div><div class="table-wrap"><table class="data-table accounting-table"><thead><tr><th>Code</th><th>Account name</th><th>Type</th><th>Report group</th><th>Normal balance</th><th>Parent account</th><th>Status</th><?php if($canEdit): ?><th>Actions</th><?php endif ?></tr></thead><tbody><?php if(!$accounts): ?><tr><td colspan="<?= $canEdit?8:7 ?>" class="empty-state">No accounts match these filters.</td></tr><?php else: foreach($accounts as $a): ?><tr><td><?=gl_h($a['account_code'])?></td><td><?=gl_h($a['account_name'])?><?=$a['is_system']?' <small>(System)</small>':''?></td><td><?=gl_h($a['account_type'])?></td><td><?=gl_h($a['report_group'])?></td><td><?=gl_h($a['normal_balance'])?></td><td><?=gl_h($a['parent_name']?($a['parent_code'].' · '.$a['parent_name']):'—')?></td><td><span class="status-pill <?=$a['is_active']?'status-posted':'status-cancelled'?>"><?=$a['is_active']?'Active':'Inactive'?></span></td><?php if($canEdit): ?><td><details><summary>Edit</summary><form method="post" class="account-form account-edit-form" data-system-confirm="Save these Chart of Accounts changes?"><input type="hidden" name="_auth_csrf" value="<?=gl_h($csrf)?>"><input type="hidden" name="action" value="edit_account"><input type="hidden" name="account_id" value="<?=$a['id']?>"><label>Account code<input name="account_code" required value="<?=gl_h($a['account_code'])?>" <?=($a['has_posted_history']?'readonly':'')?>></label><label>Account name<input name="account_name" required value="<?=gl_h($a['account_name'])?>" <?=($a['has_posted_history']?'readonly':'')?>></label><label>Type<select name="account_type" ><?php foreach($types as $t): ?><option <?=$a['account_type']===$t?'selected':''?>><?=gl_h($t)?></option><?php endforeach ?></select></label><label>Report group<select name="report_group" ><?php foreach($groups as $g): ?><option <?=$a['report_group']===$g?'selected':''?>><?=gl_h($g)?></option><?php endforeach ?></select></label><label>Normal balance<select name="normal_balance" ><?php foreach(['Debit','Credit'] as $n): ?><option <?=$a['normal_balance']===$n?'selected':''?>><?=$n?></option><?php endforeach ?></select></label><label>Parent<select name="parent_account_id" ><option value="">No parent</option><?php foreach($parentAccounts as $p): if((int)$p['id']===(int)$a['id'])continue; ?><option value="<?=$p['id']?>" <?=(int)$a['parent_account_id']===(int)$p['id']?'selected':''?>><?=gl_h($p['account_code'].' · '.$p['account_name'])?></option><?php endforeach ?></select></label><label>Description<input name="description" maxlength="255" value="<?=gl_h($a['description'])?>"></label><label class="account-status-check"><input type="checkbox" name="is_active" value="1" <?=$a['is_active']?'checked':''?>> Active</label><button class="btn btn-primary btn-sm" type="submit">Save</button></form></details></td><?php endif ?></tr><?php endforeach; endif ?></tbody></table></div></section>
</main></div></body></html>
+
