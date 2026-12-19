<?php
/** Isolated regression suite: never connects to, replaces or resets a real database. */
declare(strict_types=1);
putenv('APP_ENV=local');
putenv('DB_DRIVER=sqlite');
putenv('SESSION_DRIVER=files');
$testDb = tempnam(sys_get_temp_dir(), 'jhd-editorial-');
putenv('SQLITE_PATH=' . $testDb);
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/cards.php';
require_once __DIR__ . '/../includes/auth.php';
$db = getDB();
$db->exec(file_get_contents(__DIR__ . '/fixtures/schema.sqlite.sql'));
$db->exec(file_get_contents(__DIR__ . '/fixtures/seed.sqlite.sql'));
$db->exec("INSERT INTO posts(title,slug,post_type,status) VALUES ('Private test','private-test','article','draft')");
$checks = 0;
$themeCss = (string)file_get_contents(__DIR__ . '/../assets/css/modern-theme.css');
verify(str_contains($themeCss, '.jhd-about-strip--green'), 'green homepage banner theme exists');
verify(str_contains($themeCss, '.jhd-card--research') && str_contains($themeCss, '.jhd-card--book'), 'semantic multi-colour card families exist');
verify(str_contains($themeCss, '.jhd-article > .jhd-prose'), 'article reading text has an explicit framed surface');
verify(str_contains($themeCss, '.jhd-reading-progress__fill'), 'article reading progress style exists');
$headerMarkup = (string)file_get_contents(__DIR__ . '/../includes/header.php');
verify(str_contains($themeCss, 'body.jhd-public-site .jhd-header-row > #menuToggle'), 'mobile hamburger is anchored at the left edge');
verify(str_contains($themeCss, 'inset-inline-end: 0') && str_contains($themeCss, 'transform: translateX(-100%)'), 'RTL drawer opens from the left edge');
verify(str_contains($headerMarkup, 'visitor-tracking.js') && str_contains($headerMarkup, 'api/visitor/ping'), 'public pages load the visit tracking endpoint');
function verify(bool $ok, string $label): void {
    global $checks;
    if (!$ok) { error_log('FAIL ' . $label); throw new RuntimeException('FAIL ' . $label); }
    $checks++;
}
$before = (int)$db->query('SELECT COUNT(*) FROM posts')->fetchColumn();
verify(getMostViewedPosts() === [], 'zero views: no popular fallback');
$db->exec("UPDATE posts SET view_count=49 WHERE post_type='news'");
verify(getMostViewedPosts() === [], '49 is not eligible');
$db->exec("UPDATE posts SET view_count=50 WHERE post_type='article'");
$db->exec("UPDATE posts SET view_count=200 WHERE status='draft'");
$popular = getMostViewedPosts(99);
verify(count($popular) > 0 && count($popular) <= 3, 'max three popular');
foreach ($popular as $p) verify($p['status'] === 'published' && $p['view_count'] >= 50, 'published and >=50');
$db->exec("UPDATE posts SET view_count=75 WHERE post_type='research'");
$popular = getMostViewedPosts();
verify($popular[0]['view_count'] == 75, 'descending real counters');
$latest = getLatestPosts(99);
verify(count($latest) === 3, 'max three latest');
foreach ($latest as $p) verify($p['status'] === 'published', 'no draft latest');
$excluded = getPosts(['sort'=>'newest','limit'=>3,'exclude_ids'=>array_column($popular,'id')]);
verify(!array_intersect(array_column($excluded,'id'),array_column($popular,'id')), 'SQL exclusion fills latest without duplicates');
$cfg = jhd_normalize_home_config(['sections'=>['books'=>false], 'hero_post_id'=>1,
    'historical_key'=>'keep', 'layout'=>['popular'=>['limit'=>200], 'latest'=>['limit'=>200], 'news'=>['title'=>'خبرها','order'=>-1,'limit'=>400]]]);
verify($cfg['historical_key']==='keep' && !$cfg['sections']['books'], 'legacy settings retained');
verify($cfg['hero_mode']==='manual', 'legacy manual id retained');
verify($cfg['layout']['popular']['limit']===3 && $cfg['layout']['latest']['limit']===3, 'server enforced limit');
verify($cfg['layout']['news']['limit']===12 && $cfg['layout']['news']['order']===0, 'layout range validation');
foreach (['news','report','article','research'] as $type) {
    $p = getPosts(['type'=>$type,'limit'=>1])[0];
    $cfg = jhd_normalize_home_config(['hero_mode'=>'manual','hero_post_id'=>$p['id']]);
    $lead = jhd_home_feature($cfg);
    verify($lead['id']===$p['id'] && $lead['post_type']===$type, 'manual '.$type);
    $html = jhd_lead_story($lead);
    verify(str_contains($html,postTypeLabel($type)) && str_contains($html,sanitize($p['title'])), 'lead real title/type '.$type);
}
foreach (['book'=>'books','lesson'=>'lessons'] as $kind=>$table) {
    $id = (int)$db->query("SELECT id FROM $table WHERE status='published' LIMIT 1")->fetchColumn();
    $cfg = jhd_normalize_home_config(['hero_mode'=>'manual','hero_kind'=>$kind,'hero_post_id'=>$id]);
    $lead = jhd_home_feature($cfg);
    verify($lead && $lead['post_type']===$kind && !empty($lead['url']), 'manual '.$kind);
}
$draftId = (int)$db->query("SELECT id FROM posts WHERE status='draft' LIMIT 1")->fetchColumn();
verify(jhd_home_feature(jhd_normalize_home_config(['hero_mode'=>'manual','hero_post_id'=>$draftId]))===null, 'draft lead rejected');
verify(jhd_home_feature(jhd_normalize_home_config(['hero_mode'=>'off']))===null, 'lead disabled');
$p = getPosts(['type'=>'news','limit'=>1])[0];
$cache =& jhd_post_images_cache();
$cache[$p['id']] = [['path'=>'assets/img/logo.png','alt'=>'اول'],['path'=>'assets/img/founder.jpg','alt'=>'دوم']];
$p['featured_image']='assets/img/logo.png';
$html = renderPostCard($p);
verify(substr_count($html,'<img ')===1 && !str_contains($html,'data-jhd-gallery'), 'single card image, no popup');
$_SERVER['REQUEST_METHOD']='GET';
$_SERVER['HTTP_USER_AGENT']='Mozilla/5.0 Editorial reader';
$_SERVER['REMOTE_ADDR']='192.0.2.10';
$id = (int)$p['id'];
$count = (int)$db->query('SELECT view_count FROM posts WHERE id='.$id)->fetchColumn();
for ($i=0;$i<10;$i++) recordContentView($id);
verify((int)$db->query('SELECT view_count FROM posts WHERE id='.$id)->fetchColumn()===$count+10, 'every eligible view counts, including repeat refreshes from same visitor');
$_SERVER['REMOTE_ADDR']='192.0.2.11'; recordContentView($id);
verify((int)$db->query('SELECT view_count FROM posts WHERE id='.$id)->fetchColumn()===$count+11, 'another eligible page view increments independently of IP');
$_SERVER['REMOTE_ADDR']='192.0.2.12'; $_SERVER['HTTP_USER_AGENT']='Googlebot'; recordContentView($id);
$_SERVER['HTTP_USER_AGENT']='Mozilla/5.0'; $_SERVER['REQUEST_METHOD']='HEAD'; recordContentView($id);
verify((int)$db->query('SELECT view_count FROM posts WHERE id='.$id)->fetchColumn()===$count+11, 'bot and HEAD requests are ignored');
$_SERVER['REQUEST_METHOD']='GET'; recordContentView($draftId);
verify((int)$db->query('SELECT view_count FROM posts WHERE id='.$draftId)->fetchColumn()===200, 'draft counter unchanged');
$lessonViewId = (int)$db->query("SELECT id FROM lessons WHERE status='published' LIMIT 1")->fetchColumn();
$lessonViewsBefore = (int)$db->query('SELECT view_count FROM lessons WHERE id='.$lessonViewId)->fetchColumn();
recordContentView($lessonViewId, 'lesson');
recordContentView($lessonViewId, 'lesson');
verify((int)$db->query('SELECT view_count FROM lessons WHERE id='.$lessonViewId)->fetchColumn()===$lessonViewsBefore+2, 'each eligible lesson view increments the lesson counter');
$bookViewId = (int)$db->query("SELECT id FROM books WHERE status='published' LIMIT 1")->fetchColumn();
verify($bookViewId > 0, 'published book fixture exists for view counter');
$bookViewsBefore = (int)$db->query('SELECT view_count FROM books WHERE id='.$bookViewId)->fetchColumn();
recordContentView($bookViewId, 'book');
recordContentView($bookViewId, 'book');
verify((int)$db->query('SELECT view_count FROM books WHERE id='.$bookViewId)->fetchColumn()===$bookViewsBefore+2, 'each eligible book view increments the book counter');

$mediaFixturePath = 'tests/view-counter-media-' . $id . '.mp4';
$mediaInsert = $db->prepare("INSERT INTO media_files (ref_type, ref_id, kind, file_path, title) VALUES ('post', ?, 'video', ?, 'View counter fixture')");
$mediaInsert->execute([$id, $mediaFixturePath]);
$mediaViewId = (int)$db->lastInsertId();
verify($mediaViewId > 0, 'standalone media view fixture created');
recordContentView($mediaViewId, 'media');
recordContentView($mediaViewId, 'media');
$mediaViewsAfter = (int)$db->query('SELECT view_count FROM media_files WHERE id='.$mediaViewId)->fetchColumn();
verify($mediaViewsAfter === 2, 'each eligible standalone video view increments the media counter');

$draftMediaPath = 'tests/view-counter-draft-media-' . $draftId . '.mp4';
$draftMediaInsert = $db->prepare("INSERT INTO media_files (ref_type, ref_id, kind, file_path, title) VALUES ('post', ?, 'video', ?, 'Draft parent fixture')");
$draftMediaInsert->execute([$draftId, $draftMediaPath]);
$draftMediaViewId = (int)$db->lastInsertId();
recordContentView($draftMediaViewId, 'media');
verify((int)$db->query('SELECT view_count FROM media_files WHERE id='.$draftMediaViewId)->fetchColumn()===0, 'media linked to a draft post is not counted');
$db->prepare('DELETE FROM media_files WHERE id IN (?, ?)')->execute([$mediaViewId, $draftMediaViewId]);
$adminFixture = $db->query('SELECT * FROM users WHERE id=1')->fetch();
verify(is_array($adminFixture), 'staff view test fixture exists');
jhd_establish_session($adminFixture, false);
jhd_session_user(true);
verify(isLoggedIn(), 'staff session is active for view counter regression');
$staffViewsBefore = (int)$db->query('SELECT view_count FROM posts WHERE id='.$id)->fetchColumn();
recordContentView($id);
verify((int)$db->query('SELECT view_count FROM posts WHERE id='.$id)->fetchColumn()===$staffViewsBefore+1, 'signed-in staff public page view is counted');
$db->exec("UPDATE posts SET published_at='2026-01-01' WHERE post_type='news'");
$news = $db->query("SELECT id FROM posts WHERE post_type='news' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
$adjacent = getAdjacentPosts((int)$news[1]);
verify($adjacent['prev']['id']==$news[0] && $adjacent['next']['id']==$news[2], 'same-date neighbours use id tie-break');
verify(getAdjacentPosts((int)$news[0])['prev']===null, 'no fake previous');
verify(getAdjacentPosts((int)$news[count($news)-1])['next']===null, 'no fake next');
$related = getRelatedPosts($p);
verify(count($related) <= 3 && !in_array($p['id'],array_column($related,'id')), 'related excludes current and capped');
foreach ($related as $row) {
    $shared = $db->prepare('SELECT COUNT(*) FROM post_topics a JOIN post_topics b ON a.topic_id=b.topic_id WHERE a.post_id=? AND b.post_id=?');
    $shared->execute([$p['id'],$row['id']]);
    verify(($p['category_id'] && $row['category_id']==$p['category_id']) || (int)$shared->fetchColumn()>0, 'related has actual shared category/topic');
}
// فهرست‌های خبر/مقاله: مطلب بزرگ ابتدا، و ریل‌ها هیچ مطلبی را که همان صفحه نشان داده تکرار نمی‌کنند.
verify(jhd_listing_lead_eyebrow('newest', 'خبر') === 'آخرین خبر' && jhd_listing_lead_eyebrow('oldest', 'مقاله') === 'قدیمی‌ترین مقاله' && jhd_listing_lead_eyebrow('popular', 'پژوهش') === 'پربازدیدترین پژوهش', 'listing lead labels follow sort');
$pageNews = getPosts(['types'=>['news','announcement'],'sort'=>'newest','limit'=>6]);
$railsForPage = jhd_listing_rails($pageNews);
$railIds = array_merge(array_column($railsForPage['latest'],'id'), array_column($railsForPage['popular'],'id'));
verify(!array_intersect($railIds, array_column($pageNews,'id')), 'listing rails never repeat items shown on the same page');
$homeCfg = jhd_normalize_home_config(['hero_mode'=>'auto']);
$lead = jhd_home_feature($homeCfg);
verify($lead !== null && $lead['post_type'] !== '', 'auto lead resolves for homepage de-duplication');
// Shared archive: lead once, no repeated records, compact rows on later pages/search.
// قرارداد کارت آرشیو: article/research ردیف سردبیری (jhd-editorial-row) و بقیه
// کارت ردیفی (jhd-card--row) می‌گیرند؛ همان قراردادی که آرشیوهای عمومی را می‌سازد.
$archiveItems = getPosts(['sort'=>'newest', 'limit'=>3]);
verify(count($archiveItems) === 3, 'archive fixture has three items');
$archiveRowCounts = static function (array $posts): array {
    $card = 0; $editorial = 0;
    foreach ($posts as $row) {
        if (in_array((string)($row['post_type'] ?? ''), ['article', 'research'], true)) $editorial++;
        else $card++;
    }
    return [$card, $editorial];
};
[$restCard, $restEditorial] = $archiveRowCounts(array_slice($archiveItems, 1));
$archive = jhd_post_archive($archiveItems);
verify(substr_count($archive, 'class="jhd-lead"') === 1, 'one archive banner');
verify(substr_count($archive, 'jhd-card--row') === $restCard && substr_count($archive, '<article class="jhd-editorial-row') === $restEditorial, 'remaining stories are horizontal rows (card or editorial row by type)');
[$allCard, $allEditorial] = $archiveRowCounts($archiveItems);
foreach ([['page'=>2], ['search'=>'test']] as $options) {
    $rows = jhd_post_archive($archiveItems, $options);
    verify(!str_contains($rows, 'class="jhd-lead"') && substr_count($rows, 'jhd-card--row') === $allCard && substr_count($rows, '<article class="jhd-editorial-row') === $allEditorial, 'search and pagination keep every item compact');
}
verify(jhd_post_archive([]) === '', 'empty archive has no empty wrapper');
verify(!str_contains(jhd_post_archive([$archiveItems[0]]), 'jhd-archive-rows'), 'single item has only a banner');
$storedConfig = json_encode(jhd_normalize_home_config(['layout'=>['news'=>['title'=>'پایدار']]]));
$db->prepare("INSERT INTO settings(setting_key,value) VALUES ('homepage_config',?) ON CONFLICT(setting_key) DO UPDATE SET value=EXCLUDED.value")->execute([$storedConfig]);
$independent = newDatabaseConnection();
verify($independent->query("SELECT value FROM settings WHERE setting_key='homepage_config'")->fetchColumn()===$storedConfig, 'configuration survives a new database connection');
verify((int)$db->query('SELECT COUNT(*) FROM posts')->fetchColumn()===$before, 'all original fixture records retained');
echo "$checks editorial regression checks passed (isolated temporary SQLite)\n";
