<?php
/** Create a lesson in the real Collection → Volume → Lesson hierarchy. */
$adminTitle = 'درس جدید';
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../../includes/media.php';
require_once __DIR__ . '/../../includes/post-gallery.php';
require_once __DIR__ . '/../../includes/content-delete.php';

$error = '';
$values=['title'=>'','subject'=>'','teacher'=>'','summary'=>'','content'=>'','sources'=>'','collection_id'=>'','volume_id'=>'','lesson_number'=>'','level'=>'beginner','status'=>'draft','sort_order'=>'0','seo_title'=>'','seo_description'=>''];
$selectedTopics=[];
$collections=getLessonCollections(['active'=>null]);
$volumes=[]; foreach($collections as $collection) foreach(getLessonVolumes((int)$collection['id']) as $volume) $volumes[]=['collection'=>$collection,'volume'=>$volume];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    beginContentUploadScope();
    foreach(array_keys($values) as $key) if (isset($_POST[$key])) $values[$key]=is_string($_POST[$key]) ? trim($_POST[$key]) : $values[$key];
    $values['status']=in_array($values['status'],['published','draft'],true)?$values['status']:'draft';
    $values['level']=in_array($values['level'],['beginner','intermediate','advanced'],true)?$values['level']:'beginner';
    $collectionId=(int)$values['collection_id']; $volumeId=(int)$values['volume_id']; $lessonNo=(int)$values['lesson_number'];
    $selectedTopics=validatedTopicIds((array)($_POST['topic_ids'] ?? []));
    if (!verifyCsrfToken($_POST[CSRF_TOKEN_NAME] ?? '')) $error='خطای امنیتی.';
    elseif ($values['title']==='') $error='عنوان درس الزامی است.';
    else {
        try {
            if ($volumeId > 0) {
                $volume=getLessonVolumeById($volumeId);
                if (!$volume || ($collectionId > 0 && (int)$volume['collection_id'] !== $collectionId)) throw new RuntimeException('جلد انتخاب‌شده با دوره انتخابی هماهنگ نیست.');
                $collectionId=(int)$volume['collection_id'];
            }
            $db=getDB(); $slug=uniqueSlug('lessons',$values['title']);
            jhd_ensure_seo_columns();
            $insert=$db->prepare("INSERT INTO lessons (title,slug,subject,teacher,content,summary,sources,status,page_section,level,sort_order,lesson_number,collection_id,volume_id,created_by,created_at,updated_at,seo_title,seo_description) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW(),NOW(),?,?) RETURNING id");
            $insert->execute([$values['title'],$slug,$values['subject'] ?: null,$values['teacher'] ?: null,$values['content'] ?: null,$values['summary'] ?: null,$values['sources'] ?: null,$values['status'],'lessons',$values['level'],(int)$values['sort_order'],$lessonNo ?: null,$collectionId ?: null,$volumeId ?: null,(int)currentAdmin()['id'],$values['seo_title'] ?: null,$values['seo_description'] ?: null]);
            $lessonId=(int)$insert->fetchColumn();$insert->closeCursor(); if($lessonId<1) throw new RuntimeException('شناسه درس ایجاد نشد.');
            $context=['collection_id'=>$collectionId,'volume_id'=>$volumeId];
            $image='';$audio='';$video='';$pdf='';
            $directImage=jhdDirectUploadPath('featured_image');
            if($directImage!==''){ $image=adoptDirectUpload($directImage,'image',contentStorageFolder('lesson',$lessonId,$context)); if(!$image) throw new RuntimeException('تصویر درس مستقیم معتبر نیست.'.storageFailureHint()); }
            elseif((($_FILES['featured_image']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE)) { if ($_FILES['featured_image']['error'] !== UPLOAD_ERR_OK) throw new RuntimeException(jhd_upload_error_message((int)$_FILES['featured_image']['error'])); $image=uploadContentImage($_FILES['featured_image'],'lesson',$lessonId,$context); if(!$image) throw new RuntimeException('تصویر درس معتبر نیست.' . storageFailureHint()); }
            $directAudio=jhdDirectUploadPath('audio_file');
            if($directAudio!==''){ $audio=adoptDirectUpload($directAudio,'audio',contentStorageFolder('lesson',$lessonId,$context)); if(!$audio) throw new RuntimeException('فایل صوتی مستقیم معتبر نیست.'.storageFailureHint()); }
            elseif((($_FILES['audio_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE)) { if ($_FILES['audio_file']['error'] !== UPLOAD_ERR_OK) throw new RuntimeException(jhd_upload_error_message((int)$_FILES['audio_file']['error'])); $audio=uploadContentAudio($_FILES['audio_file'],'lesson',$lessonId,$context); if(!$audio) throw new RuntimeException('فایل صوتی معتبر نیست.' . storageFailureHint()); }
            $directVideo=jhdDirectUploadPath('video_file');
            if($directVideo!==''){ $video=adoptDirectUpload($directVideo,'video',contentStorageFolder('lesson',$lessonId,$context)); if(!$video) throw new RuntimeException('فایل ویدیویی مستقیم معتبر نیست.'.storageFailureHint()); }
            elseif((($_FILES['video_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE)) { if ($_FILES['video_file']['error'] !== UPLOAD_ERR_OK) throw new RuntimeException(jhd_upload_error_message((int)$_FILES['video_file']['error'])); $video=uploadContentVideo($_FILES['video_file'],'lesson',$lessonId,$context); if(!$video) throw new RuntimeException('فایل ویدیویی معتبر نیست.' . storageFailureHint()); }
            $directPdf=jhdDirectUploadPath('pdf_file');
            if($directPdf!==''){ $pdf=adoptDirectUpload($directPdf,'pdf',contentStorageFolder('lesson',$lessonId,$context)); if(!$pdf) throw new RuntimeException('PDF مستقیم معتبر نیست.'.storageFailureHint()); }
            elseif((($_FILES['pdf_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE)) { if ($_FILES['pdf_file']['error'] !== UPLOAD_ERR_OK) throw new RuntimeException(jhd_upload_error_message((int)$_FILES['pdf_file']['error'])); $pdf=uploadContentDocument($_FILES['pdf_file'],'lesson',$lessonId,'pdf',$context); if(!$pdf) throw new RuntimeException('PDF درس معتبر نیست.' . storageFailureHint()); }
            $db->prepare('UPDATE lessons SET featured_image=?,audio_file=?,video_file=?,pdf_file=? WHERE id=?')->execute([$image ?: null,$audio ?: null,$video ?: null,$pdf ?: null,$lessonId]);
            syncPrimaryMediaFile('lesson',$lessonId,'audio',$audio,$values['title']);
            syncPrimaryMediaFile('lesson',$lessonId,'video',$video,$values['title']);
            setLessonTopics($lessonId,$selectedTopics);
            jhd_save_featured_media_pref('lesson', $lessonId, ['mode' => (string)($_POST['featured_media_pref'] ?? 'auto')]);
            requireMediaUploads(
                handleMediaUploads('lesson', $lessonId, $_FILES['attachment_files'] ?? [], 'document', $context),
                handleMediaUploads('lesson', $lessonId, $_FILES['audio_files'] ?? [], 'audio', $context),
                handleMediaUploads('lesson', $lessonId, $_FILES['video_files'] ?? [], 'video', $context)
            );
            $_SESSION['flash_msg']='درس و پوشهٔ اختصاصی آن با موفقیت ایجاد شد.';$_SESSION['flash_type']='success';redirect(siteUrl('admin/lessons/edit?id='.$lessonId));
        } catch(Throwable $e) { error_log('lesson create failed: '.get_class($e)); if(!empty($lessonId))try{deleteContentRecord('lessons',(int)$lessonId);}catch(Throwable){} $error=$e instanceof RuntimeException?$e->getMessage():'ذخیره درس با خطا مواجه شد.'; }
    }
}
$allTopics=getTopics();
?>
<div class="d-flex justify-content-between align-items-center mb-4"><h1 class="h5 mb-0"><i class="bi bi-mortarboard ms-2"></i>درس جدید</h1><a href="<?= siteUrl('admin/lessons/') ?>" class="btn btn-outline-secondary btn-sm">بازگشت</a></div>
<?php if($error):?><div class="alert alert-danger"><?=sanitize($error)?></div><?php endif;?>
<form method="post" enctype="multipart/form-data" class="admin-form"><?=csrfField()?><div class="row g-4"><div class="col-lg-8">
<section class="admin-card mb-4"><div class="admin-card-header">محتوای درس</div><div class="admin-card-body"><div class="mb-3"><label class="form-label">عنوان <span class="text-danger">*</span></label><input class="form-control" name="title" required value="<?=sanitize((string)$values['title'])?>"></div><div class="row g-3"><div class="col-md-6"><label class="form-label">موضوع درسی</label><input class="form-control" name="subject" value="<?=sanitize((string)$values['subject'])?>"></div><div class="col-md-6"><label class="form-label">مدرس</label><input class="form-control" name="teacher" value="<?=sanitize((string)$values['teacher'])?>"></div></div><div class="mt-3"><label class="form-label">خلاصه</label><textarea rows="3" class="form-control" name="summary"><?=sanitize((string)$values['summary'])?></textarea></div><div class="mt-3"><label class="form-label">متن کامل</label><textarea rows="10" class="form-control" name="content"><?=htmlspecialchars((string)$values['content'],ENT_QUOTES,'UTF-8')?></textarea></div><div class="mt-3"><label class="form-label">منابع</label><textarea rows="4" class="form-control" name="sources"><?=sanitize((string)$values['sources'])?></textarea></div></div></section>
<section class="admin-card mb-4"><div class="admin-card-header">مسیر آموزشی</div><div class="admin-card-body"><div class="row g-3"><div class="col-md-5"><label class="form-label">دوره / مجموعه</label><select class="form-select" name="collection_id"><option value="">بدون دوره</option><?php foreach($collections as $collection):?><option value="<?= (int)$collection['id']?>" <?= (int)$values['collection_id']===(int)$collection['id']?'selected':''?>><?=sanitize($collection['title'])?></option><?php endforeach;?></select></div><div class="col-md-5"><label class="form-label">جلد / بخش</label><select class="form-select" name="volume_id"><option value="">بدون جلد</option><?php foreach($volumes as $entry):?><option value="<?= (int)$entry['volume']['id']?>" <?= (int)$values['volume_id']===(int)$entry['volume']['id']?'selected':''?>><?=sanitize($entry['collection']['title'].' — '.$entry['volume']['title'])?></option><?php endforeach;?></select></div><div class="col-md-2"><label class="form-label">شماره</label><input type="number" min="1" class="form-control" name="lesson_number" value="<?= (int)$values['lesson_number']?>"></div></div></div></section>
<section class="admin-card"><div class="admin-card-header">رسانه و فایل‌ها</div><div class="admin-card-body"><div class="row g-3"><div class="col-md-3"><label class="form-label">تصویر</label><input class="form-control" type="file" name="featured_image" accept="image/jpeg,image/png,image/gif,image/webp"></div><div class="col-md-3"><label class="form-label">صوت</label><input class="form-control" type="file" name="audio_file" accept="audio/*,.mp3,.ogg,.wav,.m4a"></div><div class="col-md-3"><label class="form-label">ویدیو</label><input class="form-control" type="file" name="video_file" accept="video/*,.mp4,.webm,.mov,.mkv"></div><div class="col-md-3"><label class="form-label">PDF</label><input class="form-control" type="file" name="pdf_file" accept="application/pdf,.pdf"></div></div><div class="row g-3 mt-2"><div class="col-md-6"><label class="form-label">صوت‌های تکمیلی</label><input class="form-control" type="file" multiple name="audio_files[]" accept="audio/*"></div><div class="col-md-6"><label class="form-label">ویدیوهای تکمیلی</label><input class="form-control" type="file" multiple name="video_files[]" accept="video/*"></div></div><div class="mt-3"><label class="form-label">فایل‌های تکمیلی</label><input class="form-control" multiple type="file" name="attachment_files[]" accept="*/*"></div></div></section>
</div><aside class="col-lg-4">
<section class="admin-card mb-3"><div class="admin-card-header">تنظیمات SEO (اختیاری)</div><div class="admin-card-body"><div class="mb-3"><label class="form-label" for="seo_title_lc">عنوان SEO</label><input class="form-control" id="seo_title_lc" name="seo_title" maxlength="300" value="<?=sanitize((string)$values['seo_title'])?>" placeholder="خالی = عنوان درس"><p class="form-text mb-0">در صورت خالی‌بودن، عنوان درس استفاده می‌شود.</p></div><div class="mb-2"><label class="form-label" for="seo_description_lc">توضیحات متا</label><textarea class="form-control" id="seo_description_lc" name="seo_description" rows="3" maxlength="500" placeholder="خالی = خلاصه درس"><?=sanitize((string)$values['seo_description'])?></textarea><p class="form-text mb-0">توصیف کوتاه یکتای این صفحه برای نتایج جستجو (حدود ۱۵۰ نویسه).</p></div></div></section>
<section class="admin-card mb-3"><div class="admin-card-header">انتشار</div><div class="admin-card-body"><label class="form-label">وضعیت</label><select class="form-select mb-3" name="status"><option value="draft" <?=$values['status']==='draft'?'selected':''?>>پیش‌نویس</option><option value="published" <?=$values['status']==='published'?'selected':''?>>منتشرشده</option></select><label class="form-label">سطح</label><select class="form-select mb-3" name="level"><option value="beginner" <?=$values['level']==='beginner'?'selected':''?>>مبتدی</option><option value="intermediate" <?=$values['level']==='intermediate'?'selected':''?>>متوسط</option><option value="advanced" <?=$values['level']==='advanced'?'selected':''?>>پیشرفته</option></select><label class="form-label">ترتیب</label><input class="form-control mb-3" type="number" name="sort_order" value="<?= (int)$values['sort_order']?>"><button class="btn btn-success w-100">ایجاد درس</button></div></section>
<section class="admin-card mb-3">
  <div class="admin-card-header"><i class="bi bi-stars ms-1"></i>انتخاب رسانه شاخص</div>
  <div class="admin-card-body">
    <select name="featured_media_pref" class="form-select form-select-sm">
      <?php foreach (jhd_featured_media_pref_options() as $pmKey => $pmLabel): ?>
        <option value="<?= sanitize($pmKey) ?>" <?= (($_POST['featured_media_pref'] ?? 'auto') === $pmKey) ? 'selected' : '' ?>><?= sanitize($pmLabel) ?></option>
      <?php endforeach; ?>
    </select>
    <div class="form-text">اگر درس تصویر و ویدیو یا صوت دارد، می‌توانید اولویت نمایش رسانه شاخص در کارت‌ها را مشخص کنید.</div>
  </div>
</section>
<section class="admin-card">
  <div class="admin-card-header d-flex justify-content-between align-items-center">
    <span><i class="bi bi-diagram-3 ms-1"></i>موضوعات علمی درس</span>
    <a href="<?= sanitize(adminUrl('topics')) ?>" target="_blank" class="small text-decoration-none">+ مدیریت</a>
  </div>
  <div class="admin-card-body">
    <?php if (!$allTopics): ?>
      <div class="text-muted small">هنوز موضوعی ثبت نشده است.</div>
    <?php else: ?>
      <div style="max-height:220px;overflow-y:auto;border:1px solid var(--admin-border);border-radius:8px;padding:8px">
        <?php foreach (getTopicFlatTree(null, 5) as $tp):
          $tpId = (int)$tp['id'];
        ?>
          <div class="form-check mb-1">
            <input class="form-check-input" type="checkbox" name="topic_ids[]" id="ltp_<?= $tpId ?>" value="<?= $tpId ?>" <?= in_array($tpId, $selectedTopics, true) ? 'checked' : '' ?>>
            <label class="form-check-label small" for="ltp_<?= $tpId ?>"><?= str_repeat('— ', (int)($tp['depth'] ?? 0)) . sanitize($tp['name']) ?></label>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
</section>
</aside></div></form>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
