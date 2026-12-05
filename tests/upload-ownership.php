<?php
/** Pure contracts; no remote calls, grants or production database access. */
declare(strict_types=1);
putenv('APP_ENV=development');
putenv('SUPABASE_URL=https://contract-test.supabase.co');
require_once __DIR__.'/../includes/storage.php';
$checks=0;
function contract(bool $ok,string $label): void {
    global $checks;
    if(!$ok) throw new RuntimeException($label);
    $checks++; echo "PASS $label\n";
}
$relative='/object/upload/sign/site-media/staging/test.mp4?token=contract';
$full='https://contract-test.supabase.co/storage/v1'.$relative;
contract(supabaseSignedUploadUrl($relative)===$full,'REST relative URL resolved against Storage, never admin origin');
contract(supabaseSignedUploadUrl('/storage/v1'.$relative)===$full,'root-relative Storage URL does not duplicate base path');
contract(supabaseSignedUploadUrl($full)===$full,'absolute URL is idempotent');
contract(supabaseSignedUploadUrl('https://foreign.example'.$relative)==='','foreign upload origin rejected');
contract(supabaseSignedUploadUrl('//foreign.example'.$relative)==='','protocol-relative upload origin rejected');
contract(supabaseSignedUploadUrl('https://contract-test.supabase.co.attacker.example'.$relative)==='','origin prefix attack rejected');
$info=supabaseNormalizeObjectInfo(['size'=>13631488,'content_type'=>'video/mp4']);
contract(!empty($info['ok']) && $info['mime']==='video/mp4' && $info['size']===13631488,'REST snake_case object info parsed without guessing MIME');
contract(supabaseNormalizeObjectInfo(['metadata'=>['size'=>100,'mimetype'=>'image/png']])['mime']==='image/png','legacy metadata remains compatible');
contract(empty(supabaseNormalizeObjectInfo(['size'=>100])['ok']),'missing MIME never becomes a fabricated successful type');
contract(empty(supabaseNormalizeObjectInfo(['size'=>0,'content_type'=>'video/mp4'])['ok']),'empty object is not a completed upload');
$path='staging/contract.mp4';
$_SESSION=[];
contract(adoptDirectUpload($path,'video','posts')==='','unowned staging path rejected before any remote or DB request');
$_SESSION['direct_uploads'][$path]=['size'=>100,'kind'=>'video','expires'=>time()-1,'verified'=>true];
contract(adoptDirectUpload($path,'video','posts')==='','expired claim rejected');
$_SESSION['direct_uploads'][$path]=['size'=>100,'kind'=>'video','expires'=>time()+60,'verified'=>false];
contract(adoptDirectUpload($path,'video','posts')==='','unfinished upload rejected');
$_SESSION['direct_uploads'][$path]['verified']=true;
contract(adoptDirectUpload($path,'image','posts')==='','media kind cannot be changed after signing');
contract(storageKey('staging/../../secret.mp4')==='','traversal rejected');
// A refusal must explain itself: the editor-facing hint names the failing step
// instead of reporting only «قابل ثبت نبود» with no way to act on it.
$_SESSION['direct_uploads'][$path]=['size'=>100,'kind'=>'video','expires'=>time()+60,'verified'=>false];
contract(adoptDirectUpload($path,'video','posts')==='','unverified claim still rejected');
$log=storageFailureLog();
contract($log!==[] && str_contains(implode(' | ',$log),'تأیید نشده'),'the refusal names the unverified transfer');
contract(str_contains(storageFailureHint(),'دلیل ذخیره‌نشدن فایل'),'the editor hint surfaces the recorded reason');
$_SESSION['direct_uploads'][$path]=['size'=>100,'kind'=>'video','expires'=>time()+60,'verified'=>true];
contract(adoptDirectUpload($path,'video','posts')==='','a claim without a pending journal row is rejected');
$log=storageFailureLog();
contract($log!==[] && str_contains(implode(' | ',$log),'pending_uploads'),'the refusal names the missing journal row');
unset($_SESSION['direct_uploads'][$path]);
contract(adoptDirectUpload($path,'video','posts')==='','a path outside the session is rejected');
$log=storageFailureLog();
contract($log!==[] && str_contains(implode(' | ',$log),'پیدا نشد'),'an unknown session claim is explained');
$before=count(storageFailureLog());
contract(storeDiagnostic('')==='' && count(storageFailureLog())===$before,'an empty diagnostic records nothing');
// ── Session lock ───────────────────────────────────────────────────────────
// An authenticated request locks the app_sessions row for its whole lifetime.
// An upload request must hand that lock back before it talks to Storage, or the
// same browser's parallel files and page reloads queue behind it and time out
// (the intermittent "sometimes it works, sometimes it errors" report).
contract(function_exists('storageSessionRelease'),'a session release helper exists for storage calls');
$storageSource=file_get_contents(__DIR__.'/../includes/storage.php');
$releaseBeforeVerify='storageSessionRelease();'."\n".'    $info = supabaseStorageObjectInfo($staging);';
contract(str_contains($storageSource,$releaseBeforeVerify),
    'adoptDirectUpload releases the session before verifying the object');
$releaseBeforeBody='storageSessionRelease();'."\n".'    $payload';
contract(str_contains($storageSource,$releaseBeforeBody),
    'the server-side upload releases the session before sending a body');
$grant=file_get_contents(__DIR__.'/../admin/storage/direct.php');
$releaseBeforeAnswer='storageSessionRelease();'."\n".'        echo json_encode([';
contract(str_contains($grant,$releaseBeforeAnswer),
    'the grant endpoint publishes the claim and releases the session');
contract(str_contains($grant,"'retry' => true"),'a rotated CSRF token is recoverable instead of fatal');
contract(str_contains($grant,'if (!$csrfOk) $fail('),'an anonymous caller is still refused');
echo "$checks upload ownership contracts passed; no live Supabase verification.\n";
