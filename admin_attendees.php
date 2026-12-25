<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/db.php';
check_admin_access();

if (empty($_SESSION['attendee_csrf'])) {
    $_SESSION['attendee_csrf'] = bin2hex(random_bytes(32));
}

$success = '';
$error = '';

$importNotice = ''; $importError = '';
$importRows = $_SESSION['community_day_import_preview'] ?? [];
$importStats = $_SESSION['community_day_import_stats'] ?? [];
$importActions = ['import_preview','import_save','import_clear'];
if ($_SERVER['REQUEST_METHOD']==='POST' && in_array($_POST['action'] ?? '',$importActions,true)) {
 if (!is_string($_POST['csrf_token'] ?? null) || !hash_equals($_SESSION['attendee_csrf'],$_POST['csrf_token'])) $importError='Session expired. Refresh the page and try again.';
 else {
  $act=$_POST['action'];
  if ($act==='import_clear') { unset($_SESSION['community_day_import_preview'],$_SESSION['community_day_import_stats']); $importRows=[];$importStats=[];$importNotice='Preview cleared.'; }
  elseif ($act==='import_preview') {
   unset($_SESSION['community_day_import_preview'],$_SESSION['community_day_import_stats']);$importRows=[];$importStats=[];
   $f=$_FILES['participants_csv'] ?? null;
   if (!$f || ($f['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK) $importError='Choose the participant CSV file.';
   elseif ((int)$f['size']>2097152 || strtolower(pathinfo((string)$f['name'],PATHINFO_EXTENSION))!=='csv') $importError='Upload a CSV file no larger than 2 MB.';
   else {
    $fh=fopen($f['tmp_name'],'r');$h=$fh?fgetcsv($fh):false;
    if (is_array($h)&&isset($h[0])) $h[0]=preg_replace('/^\xEF\xBB\xBF/','',(string)$h[0]);
    $h=is_array($h)?array_map(fn($v)=>strtolower(trim((string)$v)),$h):[];
    $ec=array_search('email',$h,true);$ic=array_search('member id',$h,true);if($ic===false)$ic=array_search('attendee_id',$h,true);$nc=array_search('name',$h,true);
    if (!$fh||$ec===false||$ic===false||$nc===false) $importError='CSV must contain Member ID, Email, and Name columns (or attendee_id, email, and name).';
    else {
     $emails=[];$ids=[];$el=$db->prepare("SELECT id,attendee_id,status FROM attendee_eligibility WHERE LOWER(email)=? LIMIT 1");$il=$db->prepare("SELECT email FROM attendee_eligibility WHERE attendee_id=? LIMIT 1");$line=1;
     while (($d=fgetcsv($fh))!==false) {
      $line++;$email=strtolower(trim((string)($d[$ec]??'')));$aid=trim((string)($d[$ic]??''));$name=trim((string)($d[$nc]??''));if($email===''&&$aid===''&&$name==='')continue;
      $x=['line'=>$line,'name'=>$name,'email'=>$email,'attendee_id'=>$aid,'status'=>'new','detail'=>'New verified participant'];
      if($name===''||strlen($name)>255){$x['status']='invalid';$x['detail']='Name is required (maximum 255 characters).';}
      elseif(!filter_var($email,FILTER_VALIDATE_EMAIL)||strlen($email)>254){$x['status']='invalid';$x['detail']='Invalid email';}
      elseif($aid===''||strlen($aid)>100){$x['status']='invalid';$x['detail']='Invalid attendee ID';}
      elseif(isset($emails[$email])||isset($ids[$aid])){$x['status']='duplicate';$x['detail']='Duplicate email or ID in CSV';}
      else {
       $emails[$email]=true;$ids[$aid]=true;$el->execute([$email]);$old=$el->fetch(PDO::FETCH_ASSOC);$il->execute([$aid]);$owner=$il->fetchColumn();
       if($owner!==false&&(!$old||strtolower((string)$owner)!==$email)){$x['status']='conflict';$x['detail']='ID assigned to another email';}
       elseif($old&&(string)($old['attendee_id']??'')===$aid&&$old['status']==='verified'){$x['status']='already_matched';$x['detail']='Already present and verified';}
       elseif($old){$x['status']='update';$x['detail']='Existing record will be marked verified';}
      }
      $importRows[]=$x;if(count($importRows)>1000){$importError='Maximum 1,000 rows per import.';$importRows=[];break;}
     }
     fclose($fh);
     if($importError===''&&!$importRows)$importError='No participant records found.';
     if($importError===''&&$importRows){
      $importStats=['total'=>count($importRows),'new'=>0,'update'=>0,'already_matched'=>0,'conflict'=>0,'invalid'=>0];
      foreach($importRows as $x){if(isset($importStats[$x['status']]))$importStats[$x['status']]++;elseif(in_array($x['status'],['invalid','duplicate'],true))$importStats['invalid']++;}
      $_SESSION['community_day_import_preview']=$importRows;$_SESSION['community_day_import_stats']=$importStats;$importNotice='Preview ready. Review before saving.';
     }
    }
   }
  } elseif($act==='import_save') {
   $importRows=$_SESSION['community_day_import_preview']??[];$blocked=array_filter($importRows,fn($x)=>in_array($x['status'],['conflict','invalid','duplicate'],true));
   if(!$importRows||$blocked)$importError='Import stopped. Resolve all conflicts and invalid rows first.';
   else try {
    $db->beginTransaction();$il=$db->prepare("SELECT email FROM attendee_eligibility WHERE attendee_id=? LIMIT 1");
    $up=$db->prepare("INSERT INTO attendee_eligibility(name,email,attendee_id,status,verified_at) VALUES(?,?,?,'verified',NOW()) ON DUPLICATE KEY UPDATE name=VALUES(name),attendee_id=VALUES(attendee_id),status='verified',verified_at=NOW()");
    foreach($importRows as $x){$il->execute([$x['attendee_id']]);$owner=$il->fetchColumn();if($owner!==false&&strtolower((string)$owner)!==$x['email'])throw new RuntimeException('An attendee ID is now assigned to another email. Nothing was saved.');$up->execute([$x['name'],$x['email'],$x['attendee_id']]);}
    $n=count($importRows);$db->commit();unset($_SESSION['community_day_import_preview'],$_SESSION['community_day_import_stats']);$importRows=[];$importStats=[];$importNotice="$n participant records imported or updated and marked verified.";
   } catch(Throwable $e){if($db->inTransaction())$db->rollBack();error_log('Community Day import: '.$e->getMessage());$importError=$e instanceof RuntimeException?$e->getMessage():'Import failed. No records were saved.';}
  }
 }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !in_array($_POST['action'] ?? '', $importActions, true)) {
    $token = $_POST['csrf_token'] ?? '';
    if (!is_string($token) || !hash_equals($_SESSION['attendee_csrf'], $token)) {
        $error = 'Your session expired. Refresh the page and try again.';
    } else {
        $action = $_POST['action'] ?? '';
        try {
            if ($action === 'save_attendee') {
                $name = trim((string)($_POST['name'] ?? ''));
                $email = strtolower(trim($_POST['email'] ?? ''));
                $status = $_POST['status'] ?? 'unverified';
                if ($name === '' || strlen($name) > 255) {
                    $error = 'Please enter a name (maximum 255 characters).';
                } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
                    $error = 'Please enter a valid email address.';
                } elseif (!in_array($status, ['verified', 'unverified'], true)) {
                    $error = 'Please select a valid verification status.';
                } else {
                    $verifiedAt = $status === 'verified' ? date('Y-m-d H:i:s') : null;
                    $attendeeId = trim((string)($_POST['attendee_id'] ?? ''));
                    if (strlen($attendeeId) > 100) {
                        $error = 'Attendee ID must be 100 characters or fewer.';
                    } else {
                        $attendeeId = $attendeeId === '' ? null : $attendeeId;
                        $stmt = $db->prepare(
                            "INSERT INTO attendee_eligibility (name, email, attendee_id, status, verified_at)
                             VALUES (?, ?, ?, ?, ?)
                             ON DUPLICATE KEY UPDATE name = VALUES(name), status = VALUES(status),
                             verified_at = VALUES(verified_at),
                             attendee_id = IF(VALUES(attendee_id) IS NULL, attendee_id, VALUES(attendee_id))"
                        );
                        $stmt->execute([$name, $email, $attendeeId, $status, $verifiedAt]);
                        $success = 'Participant name, email and ID saved successfully.';
                    }
                }
            } elseif ($action === 'edit_attendee') {
                $id = (int)($_POST['id'] ?? 0);
                $name = trim((string)($_POST['name'] ?? ''));
                $email = strtolower(trim((string)($_POST['email'] ?? '')));
                $attendeeId = trim((string)($_POST['attendee_id'] ?? ''));
                if ($id < 1 || $name === '' || strlen($name) > 255 || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
                    $error = 'Enter a valid email address.';
                } elseif (strlen($attendeeId) > 100) {
                    $error = 'Attendee ID must be 100 characters or fewer.';
                } else {
                    $attendeeId = $attendeeId === '' ? null : $attendeeId;
                    $stmt = $db->prepare("UPDATE attendee_eligibility SET name = ?, email = ?, attendee_id = ? WHERE id = ?");
                    $stmt->execute([$name, $email, $attendeeId, $id]);
                    $success = 'Participant name, email and ID updated successfully.';
                }
            } elseif ($action === 'update_status') {
                $id = (int) ($_POST['id'] ?? 0);
                $status = $_POST['status'] ?? '';
                if ($id < 1 || !in_array($status, ['verified', 'unverified'], true)) {
                    $error = 'Invalid attendee or status.';
                } else {
                    $verifiedAt = $status === 'verified' ? date('Y-m-d H:i:s') : null;
                    $stmt = $db->prepare("UPDATE attendee_eligibility SET status = ?, verified_at = ? WHERE id = ?");
                    $stmt->execute([$status, $verifiedAt, $id]);
                    $success = 'Attendee verification status updated.';
                }
            } elseif ($action === 'delete_attendee') {
                $id = (int) ($_POST['id'] ?? 0);
                if ($id < 1) {
                    $error = 'Invalid attendee record.';
                } else {
                    $stmt = $db->prepare("DELETE FROM attendee_eligibility WHERE id = ?");
                    $stmt->execute([$id]);
                    $success = 'Attendee email removed.';
                }
            } else {
                $error = 'Unknown request.';
            }
        } catch (PDOException $e) {
            error_log('Attendee eligibility admin error: ' . $e->getMessage());
            $error = 'Could not save the attendee record. Please try again.';
        }
    }
}

$searchTerm = trim((string)($_GET['search_term'] ?? $_GET['search_email'] ?? ''));
$searchAttendee = null;
$searchError = '';
if ($searchTerm !== '') {
    if (strlen($searchTerm) > 254 || (strpos($searchTerm, '@') !== false && !filter_var($searchTerm, FILTER_VALIDATE_EMAIL))) {
        $searchError = 'Enter a valid email address or attendee ID.';
    } else {
        if (strpos($searchTerm, '@') !== false) {
            $lookup = $db->prepare("SELECT id, name, email, attendee_id, status, verified_at FROM attendee_eligibility WHERE LOWER(email) = ? LIMIT 1");
            $lookup->execute([strtolower($searchTerm)]);
        } else {
            $lookup = $db->prepare("SELECT id, name, email, attendee_id, status, verified_at FROM attendee_eligibility WHERE attendee_id = ? LIMIT 1");
            $lookup->execute([$searchTerm]);
        }
        $searchAttendee = $lookup->fetch(PDO::FETCH_ASSOC) ?: false;
    }
}
if ($searchTerm !== '' && $searchError === '' && $searchAttendee !== false) {
    $list = $db->prepare("SELECT id, name, email, attendee_id, status, verified_at, created_at FROM attendee_eligibility WHERE id = ?");
    $list->execute([(int)$searchAttendee['id']]);
    $attendees = $list->fetchAll(PDO::FETCH_ASSOC);
} elseif ($searchTerm !== '' && $searchError === '') {
    $attendees = [];
} else {
    $attendees = $db->query("SELECT id, name, email, attendee_id, status, verified_at, created_at FROM attendee_eligibility ORDER BY (attendee_id IS NULL) ASC, CASE WHEN attendee_id REGEXP '^[0-9]+$' THEN 0 ELSE 1 END ASC, CASE WHEN attendee_id REGEXP '^[0-9]+$' THEN CAST(attendee_id AS UNSIGNED) ELSE NULL END ASC, attendee_id ASC, email ASC")->fetchAll(PDO::FETCH_ASSOC);
}
require_once __DIR__ . '/includes/header.php';
?>

<main class="mx-auto max-w-6xl px-4 sm:px-6 py-10">
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4 mb-8">
        <div>
            <p class="text-xs font-black uppercase tracking-widest text-emerald-500">AWS Student Community Day 2026</p>
            <h1 class="text-3xl font-black mt-2">Verified Attendees</h1>
            <p class="text-sm opacity-70 mt-2">Manage attendee email verification and assigned IDs for event entry.</p>
        </div>
        <a href="<?= is_super_admin() ? 'admin.php' : 'index.php' ?>" class="rounded-xl border border-slate-300 dark:border-white/20 px-4 py-2 text-sm font-bold"><?= is_super_admin() ? 'Back to Admin' : 'Back to Website' ?></a>
    </div>

    <?php if ($success): ?>
        <div class="rounded-xl border border-emerald-500/30 bg-emerald-500/10 text-emerald-600 dark:text-emerald-300 p-4 mb-6 text-sm font-bold"><?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>
    <?php if ($error): ?>
        <div class="rounded-xl border border-red-500/30 bg-red-500/10 text-red-600 dark:text-red-300 p-4 mb-6 text-sm font-bold"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>


    <?php if ($importNotice): ?><div class="rounded-xl bg-emerald-500/10 p-4 mb-6 text-sm font-bold"><?= htmlspecialchars($importNotice, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
    <?php if ($importError): ?><div class="rounded-xl bg-red-500/10 p-4 mb-6 text-sm font-bold"><?= htmlspecialchars($importError, ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
    <section class="rounded-3xl border border-blue-500/30 bg-blue-500/5 p-6 mb-8">
      <h2 class="text-lg font-black mb-2">Import Community Day participants</h2>
      <p class="text-sm opacity-70 mb-4">Admin-only. Upload CSV with Member ID, Email, and Name columns. Imported records are marked verified; this list is never displayed publicly.</p>
      <form method="post" enctype="multipart/form-data" class="flex flex-col sm:flex-row gap-3 items-end">
       <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['attendee_csrf'], ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="action" value="import_preview">
       <label class="block text-xs font-bold flex-1 w-full">Participant CSV<input type="file" name="participants_csv" accept=".csv,text/csv" required class="mt-2 block w-full rounded-xl border p-3 text-sm"></label>
       <button class="rounded-xl bg-blue-600 text-white font-bold px-6 py-3 text-sm">Preview import</button>
      </form>
      <?php if ($importStats): ?><div class="grid grid-cols-2 sm:grid-cols-6 gap-3 mt-5 text-sm"><?php foreach(['total'=>'Total','new'=>'New','update'=>'Updates','already_matched'=>'Already matched','conflict'=>'Conflicts','invalid'=>'Invalid'] as $k=>$v): ?><div class="rounded-xl border p-3"><p class="text-xs opacity-60"><?= $v ?></p><p class="text-xl font-black"><?= (int)($importStats[$k]??0) ?></p></div><?php endforeach; ?></div>
       <div class="overflow-auto mt-4 max-h-72"><table class="w-full text-xs text-left"><thead><tr><th class="p-2">Name</th><th class="p-2">Email</th><th class="p-2">ID</th><th class="p-2">Result</th><th class="p-2">Details</th></tr></thead><tbody><?php foreach($importRows as $x): ?><tr class="border-t"><td class="p-2"><?= htmlspecialchars($x['name'],ENT_QUOTES,'UTF-8') ?></td><td class="p-2"><?= htmlspecialchars($x['email'],ENT_QUOTES,'UTF-8') ?></td><td class="p-2"><?= htmlspecialchars($x['attendee_id'],ENT_QUOTES,'UTF-8') ?></td><td class="p-2"><?= htmlspecialchars(strtoupper($x['status']),ENT_QUOTES,'UTF-8') ?></td><td class="p-2"><?= htmlspecialchars($x['detail'],ENT_QUOTES,'UTF-8') ?></td></tr><?php endforeach; ?></tbody></table></div>
       <?php if(empty($importStats['conflict'])&&empty($importStats['invalid'])): ?><form method="post" class="mt-4" onsubmit="return confirm('Save these participants as verified?')"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['attendee_csrf'],ENT_QUOTES,'UTF-8') ?>"><input type="hidden" name="action" value="import_save"><button class="rounded-xl bg-emerald-600 text-white font-bold px-5 py-3 text-sm">Save participant records</button></form><?php endif; ?>
       <form method="post" class="mt-2"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['attendee_csrf'],ENT_QUOTES,'UTF-8') ?>"><input type="hidden" name="action" value="import_clear"><button class="text-xs underline">Clear preview</button></form>
      <?php endif; ?>
    </section>
    <section class="rounded-3xl border border-slate-200 dark:border-white/10 bg-white dark:bg-white/[0.02] p-6 mb-8">
        <h2 class="text-lg font-black mb-3">Search by email or attendee ID</h2>
        <form method="get" class="flex flex-col gap-3 sm:flex-row">
            <input type="text" name="search_term" required maxlength="254" value="<?= htmlspecialchars($searchTerm, ENT_QUOTES, 'UTF-8') ?>" placeholder="Enter attendee email or assigned ID" class="flex-1 rounded-xl border border-slate-300 dark:border-white/15 bg-transparent px-4 py-3 text-sm">
            <button type="submit" class="rounded-xl bg-blue-600 hover:bg-blue-700 text-white font-bold px-6 py-3 text-sm">Search</button>
            <?php if ($searchTerm !== ''): ?><a href="admin_attendees.php" class="rounded-xl border border-slate-300 dark:border-white/20 px-5 py-3 text-sm font-bold text-center">Clear</a><?php endif; ?>
        </form>
        <?php if ($searchError): ?>
            <p class="mt-3 text-sm font-bold text-red-500"><?= htmlspecialchars($searchError, ENT_QUOTES, 'UTF-8') ?></p>
        <?php elseif ($searchTerm !== '' && $searchAttendee === false): ?>
            <p class="mt-3 rounded-xl bg-amber-500/10 p-3 text-sm font-bold text-amber-700 dark:text-amber-300">No attendee matched that email address or ID.</p>
        <?php elseif (is_array($searchAttendee)): ?>
            <div class="mt-4 rounded-xl bg-emerald-500/10 p-4 text-sm">
                <p class="font-black text-emerald-700 dark:text-emerald-300">Email found in attendee database</p>
                <p class="mt-2">Name: <b><?= htmlspecialchars($searchAttendee['name'] ?? '', ENT_QUOTES, 'UTF-8') ?></b></p>
                <p class="mt-1">Email: <b><?= htmlspecialchars($searchAttendee['email'], ENT_QUOTES, 'UTF-8') ?></b></p>
                <p class="mt-1">Attendee ID: <b><?= htmlspecialchars($searchAttendee['attendee_id'] ?: 'Not assigned', ENT_QUOTES, 'UTF-8') ?></b></p>
                <p class="mt-1">Registration status: <b><?= htmlspecialchars(ucfirst($searchAttendee['status']), ENT_QUOTES, 'UTF-8') ?></b></p>
                <p class="mt-1">Verified at: <?= $searchAttendee['verified_at'] ? htmlspecialchars($searchAttendee['verified_at'], ENT_QUOTES, 'UTF-8') : '—' ?></p>
            </div>
        <?php endif; ?>
    </section>

    <section class="rounded-3xl border border-slate-200 dark:border-white/10 bg-white dark:bg-white/[0.02] p-6 mb-8">
        <h2 class="text-lg font-black mb-4">Add or update participant</h2>
        <form method="post" class="grid gap-4 md:grid-cols-[1fr_1fr_180px_220px_auto] items-end">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['attendee_csrf'], ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="action" value="save_attendee">
            <label class="block text-xs font-bold">
                Participant name
                <input type="text" name="name" required maxlength="255" placeholder="Full name" class="mt-2 w-full rounded-xl border border-slate-300 dark:border-white/15 bg-transparent px-4 py-3 text-sm">
            </label>
            <label class="block text-xs font-bold">
                Email address
                <input type="email" name="email" required maxlength="254" placeholder="attendee@example.com"
                    class="mt-2 w-full rounded-xl border border-slate-300 dark:border-white/15 bg-transparent px-4 py-3 text-sm">
            </label>
            <label class="block text-xs font-bold">
                Attendee ID (optional)
                <input type="text" name="attendee_id" maxlength="100" placeholder="e.g. 342"
                    class="mt-2 w-full rounded-xl border border-slate-300 dark:border-white/15 bg-transparent px-4 py-3 text-sm">
            </label>
            <label class="block text-xs font-bold">
                Payment / verification status
                <select name="status" class="mt-2 w-full rounded-xl border border-slate-300 dark:border-white/15 bg-transparent px-4 py-3 text-sm">
                    <option value="verified">Verified / Paid</option>
                    <option value="unverified">Unverified / Not paid</option>
                </select>
            </label>
            <button type="submit" class="rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-black px-6 py-3 text-sm">Save attendee</button>
        </form>
        <p class="text-xs opacity-60 mt-3">If the email already exists, its status will be updated. Leaving the ID blank preserves an existing ID; you can assign one here or later using Edit.</p>
    </section>

    <section class="rounded-3xl border border-slate-200 dark:border-white/10 overflow-hidden">
        <div class="p-6 border-b border-slate-200 dark:border-white/10 flex items-center justify-between gap-3">
            <h2 class="text-lg font-black">Attendee email records</h2>
            <span class="text-xs opacity-60"><?= count($attendees) ?> record(s)</span>
        </div>
        <?php if (!$attendees): ?>
            <p class="p-6 text-sm opacity-70">No attendee emails have been added yet.</p>
        <?php else: ?>
            <div class="overflow-x-auto">
                <table class="w-full text-sm text-left">
                    <thead class="bg-slate-100 dark:bg-white/5 text-xs uppercase tracking-wider">
                        <tr><th class="p-4">Name</th><th class="p-4">Email</th><th class="p-4">Attendee ID</th><th class="p-4">Status</th><th class="p-4">Verified at</th><th class="p-4">Actions</th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($attendees as $attendee): ?>
                        <tr class="border-t border-slate-200 dark:border-white/10">
                            <td class="p-4 font-semibold"><?= htmlspecialchars($attendee['name'] ?? '', ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="p-4 font-semibold"><?= htmlspecialchars($attendee['email'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="p-4 font-mono font-bold"><?= htmlspecialchars($attendee['attendee_id'] ?: 'Not assigned', ENT_QUOTES, 'UTF-8') ?></td>
                            <td class="p-4">
                                <span class="rounded-full px-3 py-1 text-xs font-bold <?= $attendee['status'] === 'verified' ? 'bg-emerald-500/15 text-emerald-600 dark:text-emerald-300' : 'bg-amber-500/15 text-amber-700 dark:text-amber-300' ?>">
                                    <?= htmlspecialchars(ucfirst($attendee['status']), ENT_QUOTES, 'UTF-8') ?>
                                </span>
                            </td>
                            <td class="p-4 text-xs opacity-70"><?= $attendee['verified_at'] ? htmlspecialchars($attendee['verified_at'], ENT_QUOTES, 'UTF-8') : '—' ?></td>
                            <td class="p-4">
                                <div class="flex flex-col gap-2 min-w-[280px]">
                                    <details>
                                        <summary class="cursor-pointer rounded-lg border border-blue-400 text-blue-600 dark:text-blue-300 px-3 py-2 text-xs font-bold inline-block">Edit participant</summary>
                                        <form method="post" class="mt-2 grid gap-2">
                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['attendee_csrf'], ENT_QUOTES, 'UTF-8') ?>">
                                            <input type="hidden" name="action" value="edit_attendee">
                                            <input type="hidden" name="id" value="<?= (int)$attendee['id'] ?>">
                                            <label class="text-xs font-bold">Name
                                                <input type="text" name="name" required maxlength="255" value="<?= htmlspecialchars($attendee['name'] ?? '', ENT_QUOTES, 'UTF-8') ?>" class="mt-1 w-full rounded-lg border border-slate-300 dark:border-white/15 bg-transparent px-3 py-2">
                                            </label>
                                            <label class="text-xs font-bold">Email
                                                <input type="email" name="email" required maxlength="254" value="<?= htmlspecialchars($attendee['email'], ENT_QUOTES, 'UTF-8') ?>" class="mt-1 w-full rounded-lg border border-slate-300 dark:border-white/15 bg-transparent px-3 py-2">
                                            </label>
                                            <label class="text-xs font-bold">Attendee ID
                                                <input type="text" name="attendee_id" maxlength="100" value="<?= htmlspecialchars($attendee['attendee_id'] ?? '', ENT_QUOTES, 'UTF-8') ?>" placeholder="Leave blank to clear ID" class="mt-1 w-full rounded-lg border border-slate-300 dark:border-white/15 bg-transparent px-3 py-2">
                                            </label>
                                            <button class="rounded-lg bg-blue-600 text-white px-3 py-2 text-xs font-bold">Save changes</button>
                                        </form>
                                    </details>
                                    <div class="flex flex-wrap gap-2">
                                    <form method="post">
                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['attendee_csrf'], ENT_QUOTES, 'UTF-8') ?>">
                                        <input type="hidden" name="action" value="update_status">
                                        <input type="hidden" name="id" value="<?= (int) $attendee['id'] ?>">
                                        <input type="hidden" name="status" value="<?= $attendee['status'] === 'verified' ? 'unverified' : 'verified' ?>">
                                        <button class="rounded-lg border border-slate-300 dark:border-white/20 px-3 py-2 text-xs font-bold"><?= $attendee['status'] === 'verified' ? 'Mark unverified' : 'Mark verified' ?></button>
                                    </form>
                                    <form method="post" onsubmit="return confirm('Remove this attendee email?');">
                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['attendee_csrf'], ENT_QUOTES, 'UTF-8') ?>">
                                        <input type="hidden" name="action" value="delete_attendee">
                                        <input type="hidden" name="id" value="<?= (int) $attendee['id'] ?>">
                                        <button class="rounded-lg border border-red-400 text-red-600 dark:text-red-300 px-3 py-2 text-xs font-bold">Delete</button>
                                    </form>
                                    </div>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
</main>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
