<?php
require_once __DIR__ . '/layout.php';
require_once __DIR__.'/finance.php';
require_once __DIR__.'/client-development.php';
require_once __DIR__.'/monthly-meeting.php';
require_once __DIR__.'/meeting-agenda.php';
require_once __DIR__.'/client-intake.php';
require_once __DIR__.'/client-design.php';
require_once __DIR__.'/client-billing.php';
require_once __DIR__.'/client-services.php';
$user=require_roles(['admin','manager']);
$id=(int)($_GET['id'] ?? 0);
$record=$id?one('SELECT * FROM clients WHERE id=? AND deleted_at IS NULL',[$id]):null;
if ($id && !$record) fail(404,'Client not found.');
// Live check from the meeting date box: is that day free? (one client a day — no other client's meeting or shoot)
if (isset($_GET['meeting_check'])) {
    $checkDate=(string)$_GET['meeting_check'];
    header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$checkDate) || !checkdate((int)substr($checkDate,5,2),(int)substr($checkDate,8,2),(int)substr($checkDate,0,4))) { echo json_encode(['ok'=>false]); exit; }
    echo json_encode(['ok'=>true,'clashes'=>meeting_day_clashes($checkDate,($_GET['scope']??'permanent')!=='months',$id)],JSON_UNESCAPED_UNICODE);
    exit;
}
$login=$record && $record['user_id']?one('SELECT username,credential_cipher FROM users WHERE id=?',[$record['user_id']]):null;
$error=null;
$managerOptions=rows("SELECT id,full_name,role FROM users WHERE role IN ('admin','manager','employee') AND account_status='active' AND deleted_at IS NULL ORDER BY full_name");
if ($_SERVER['REQUEST_METHOD']==='POST') {
    check_csrf(); $savedFile=null;
    try {
        $action=$_POST['action']??'save_client';
        if ($action==='update_payment') {
            if (!$id) throw new InvalidArgumentException('Select a client before editing a payment.');
            save_client_receipt($id, (int) $user['id'], positive_id($_POST['payment_id'] ?? null));
            flash('Saved payment updated.');
            redirect('admin-add-client.php?id='.$id.'&payments=1#saved-payments');
        }
        if ($action!=='save_client') throw new InvalidArgumentException('Invalid action.');
        // Client categories: Digital Marketing keeps the old "Normal" client fields (services, meetings, social media…).
        $categories=client_categories_input($_POST['client_categories']??null);
        $marketingMode=in_array('digital_marketing',$categories,true);
        $websiteMode=!$marketingMode;
        $category='chosen';
        $clientPurpose=$_POST['client_purpose']??'project';
        if (!is_string($clientPurpose) || !in_array($clientPurpose,['project','quotation'],true)) throw new InvalidArgumentException('Choose Project or For quotation.');
        $name=text_input('client_name',150);
        $website=text_input('website_url',2048,false);
        if ($website!=='' && (!filter_var($website,FILTER_VALIDATE_URL) || !in_array(strtolower(parse_url($website,PHP_URL_SCHEME)??''),['http','https'],true))) { throw new InvalidArgumentException('Enter an http:// or https:// website URL.'); }
        $loginName=optional_text('login_username',100); $loginPassword=$_POST['login_password']??'';
        if (!is_string($loginPassword) || ($loginPassword!=='' && (strlen($loginPassword)<8 || strlen($loginPassword)>72))) throw new InvalidArgumentException('Client password must have 8-72 characters.');
        if ($loginName!=='' && !preg_match('/^[A-Za-z0-9._ -]{3,100}$/D',$loginName)) throw new InvalidArgumentException('Client username must have 3-100 letters, numbers, spaces, dots, underscores or hyphens.');
        if (($loginName!=='' && empty($record['user_id']) && $loginPassword==='') || ($loginPassword!=='' && $loginName==='') || (!empty($record['user_id']) && $loginName==='')) throw new InvalidArgumentException('Enter the client login username and password. Existing logins require a username.');
        $extra=['phone'=>optional_text('phone',30),'starting_date'=>optional_date('starting_date')];
        if (array_key_exists('package', $_POST)) $extra['package'] = optional_text('package');
        foreach (CLIENT_DESIGN_FIELDS as $key=>[$label,$limit]) {
            if (isset($_POST[$key])) $extra[$key]=optional_text($key,$limit);
        }
        $developmentInput=client_development_category_input($categories,$_POST);
        $extra['development_services']=$developmentInput?json_encode($developmentInput,JSON_THROW_ON_ERROR):null;
        $itemsInput=['branding'=>in_array('branding',$categories,true)?client_line_items_input($_POST['branding_items']??null,'branding'):[],
            'other'=>in_array('other',$categories,true)?client_line_items_input($_POST['other_items']??null,'other'):[]];
        if (in_array('other',$categories,true) && !$itemsInput['other']) throw new InvalidArgumentException('Add at least one item for Other (e.g. Logo, price and remark).');
        $extra['client_categories']=implode(',',$categories);
        $extra['service_items']=json_encode($itemsInput,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        $extra['printing_details']=in_array('printing',$categories,true)?json_encode(client_printing_input($_POST['printing']??null),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE):($record['printing_details']??null);
        $extra['service_guidelines']=json_encode(client_guidelines_input($_POST['guidelines']??null,$categories),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        $extra['status_remark']=optional_text('status_remark',1000);
        // Paid ads are optional: when switched off, the saved budget and entries are kept but hidden.
        if (!$marketingMode) $extra['paid_ads']=$record['paid_ads']??null;
        elseif (isset($_POST['paid_ads_on'])) $extra['paid_ads']=json_encode(client_paid_ads_input($_POST['paid_ads']??null),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        else $extra['paid_ads']=json_encode(['enabled'=>false]+client_paid_ads($record??[]),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        // Website, domain & GMB: for Digital Marketing, Website, App and Software clients.
        if ($marketingMode || array_intersect(['website','mobile_app','software'],$categories)) {
            if (!is_string($_POST['domain_password']??'') || strlen($_POST['domain_password']??'')>1000) throw new InvalidArgumentException('Passwords must be 1,000 characters or fewer.');
            $extra+=['domain_name'=>optional_text('domain_name',255),'domain_provider'=>optional_text('domain_provider',100),'domain_username'=>optional_text('domain_username',255),'domain_password_cipher'=>($_POST['domain_password']??'')!==''?credential_encrypt($_POST['domain_password']):($record['domain_password_cipher']??null),'domain_expiry'=>optional_date('domain_expiry'),'gmb_url'=>optional_text('gmb_url',2048),'gmb_access_granted'=>($_POST['gmb_access_granted']??'')==='1'?1:0];
            if ($extra['gmb_url']!=='' && (!filter_var($extra['gmb_url'],FILTER_VALIDATE_URL) || !in_array(strtolower(parse_url($extra['gmb_url'],PHP_URL_SCHEME)??''),['http','https'],true))) throw new InvalidArgumentException('Enter a valid http:// or https:// GMB link.');
        }
        $meetingOverride=null;
        $validSocialLinks=[];
        if (!$websiteMode) {
            $socialLinks=$_POST['social_links']??[];
            if (!is_array($socialLinks) || count($socialLinks)>50) throw new InvalidArgumentException('Add up to 50 social media links.');
            foreach ($socialLinks as $link) {
                if (!is_array($link)) throw new InvalidArgumentException('Invalid social media link.');
                $platformValue=$link['platform']??'';
                $urlValue=$link['url']??'';
                if (!is_string($platformValue) || !is_string($urlValue)) throw new InvalidArgumentException('Invalid social media link.');
                $platform=trim($platformValue);
                $url=trim($urlValue);
                $socialUsername=$link['username']??''; $socialPassword=$link['password']??'';
                if (!is_string($socialUsername) || !is_string($socialPassword) || mb_strlen($socialUsername)>255 || strlen($socialPassword)>1000) throw new InvalidArgumentException('Invalid social username or password.');
                if ($platform==='' && $url==='' && $socialUsername==='' && $socialPassword==='') continue;
                $cipher=null;
                if ($id && !empty($link['id'])) $cipher=one('SELECT password_cipher FROM client_social_links WHERE id=? AND client_id=?',[(int)$link['id'],$id])['password_cipher']??null;
                if (!empty($link['clear_password'])) $cipher=null;
                if ($socialPassword!=='') $cipher=credential_encrypt($socialPassword);
                if ($platform==='' || mb_strlen($platform)>100) throw new InvalidArgumentException('Enter a platform name up to 100 characters for each social media link.');
                if (!filter_var($url,FILTER_VALIDATE_URL) || !in_array(strtolower(parse_url($url,PHP_URL_SCHEME)??''),['http','https'],true) || strlen($url)>2048) throw new InvalidArgumentException('Enter a valid http:// or https:// URL for each social media link.');
                $validSocialLinks[]=['platform'=>$platform,'url'=>$url,'username'=>$socialUsername,'cipher'=>$cipher];
            }
            $clientType=$_POST['client_type']??'non-premium';
            if (!in_array($clientType,['premium','non-premium'],true)) throw new InvalidArgumentException('Select a valid client type.');
            $legacySocialUrl=$validSocialLinks[0]['url']??'';
            if (!is_string($_POST['gmb_password']??'') || strlen($_POST['gmb_password']??'')>1000) throw new InvalidArgumentException('Passwords must be 1,000 characters or fewer.');
            $extra+=['client_type'=>$clientType,'ending_date'=>optional_date('ending_date'),'social_media_url'=>$legacySocialUrl,'gmb_username'=>optional_text('gmb_username',255),'gmb_password_cipher'=>($_POST['gmb_password']??'')!==''?credential_encrypt($_POST['gmb_password']):($record['gmb_password_cipher']??null)];
            if ($extra['starting_date'] && $extra['ending_date'] && $extra['ending_date']<$extra['starting_date']) throw new InvalidArgumentException('Ending date cannot be before starting date.');
            if ($extra['social_media_url']!=='' && (!filter_var($extra['social_media_url'],FILTER_VALIDATE_URL) || !in_array(strtolower(parse_url($extra['social_media_url'],PHP_URL_SCHEME)??''),['http','https'],true))) throw new InvalidArgumentException('Enter valid http:// or https:// social media URLs.');
            foreach (['monthly_reels','monthly_posters','monthly_carousels','monthly_blogs'] as $key) {
                $number=filter_var($_POST[$key]??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>1000000]]);
                if ($number===false) throw new InvalidArgumentException('Monthly work quantities must be whole numbers from 0 to 1,000,000.');
                $extra[$key]=$number;
            }
            $extra['monthly_work_remark']=optional_text('monthly_work_remark',5000);
            // Monthly meeting: a date (its day repeats every month, e.g. 19 Nov → the 19th of every month) + time + how we meet.
            $meetingDate=trim((string)($_POST['meeting_date']??''));
            $meetingDay=$meetingDate!==''?(preg_match('/^\d{4}-\d{2}-\d{2}$/D',$meetingDate)&&checkdate((int)substr($meetingDate,5,2),(int)substr($meetingDate,8,2),(int)substr($meetingDate,0,4))?(int)substr($meetingDate,8,2):false):trim((string)($_POST['meeting_day']??''));
            if ($meetingDay===false) throw new InvalidArgumentException('Choose a valid monthly meeting date.');
            if ($meetingDay!=='') {
                $meetingDay=filter_var($meetingDay,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>31]]);
                if ($meetingDay===false) throw new InvalidArgumentException('Choose a valid monthly meeting date.');
                $meetingTime=trim((string)($_POST['meeting_time']??''));
                if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/D',$meetingTime)) throw new InvalidArgumentException('Choose the monthly meeting time.');
                $extra['meeting_day']=$meetingDay; $extra['meeting_time']=substr($meetingTime,0,5).':00';
            } else { $extra['meeting_day']=null; $extra['meeting_time']=null; }
            // Editing a client that already has a meeting: a new day / time can apply only for some months,
            // after which the usual day / time comes back. Then the client's own day / time stay as they are.
            if ($record && !empty($record['meeting_day']) && $extra['meeting_day']!==null && ($_POST['meeting_scope']??'permanent')==='months'
                && ((int)$extra['meeting_day']!==(int)$record['meeting_day'] || $extra['meeting_time']!==(string)$record['meeting_time'])) {
                // The changed months start from the month of the new date (e.g. 23 Dec 2026 for 3 months → Dec, Jan, Feb).
                $startMonth=$meetingDate!==''?substr($meetingDate,0,7):date('Y-m');
                if ($meetingDate!=='' && $meetingDate<date('Y-m-d')) throw new InvalidArgumentException('For a change of some months, choose today or a future meeting date.');
                if ($startMonth>date('Y-m',strtotime('first day of this month +23 months'))) throw new InvalidArgumentException('Choose a meeting date within the next 2 years.');
                $months=filter_var($_POST['meeting_months']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>24]]);
                if ($months===false || $months===null) throw new InvalidArgumentException('Enter for how many months the new meeting date applies (1 to 24).');
                $meetingOverride=['meeting_day'=>$extra['meeting_day'],'meeting_time'=>$extra['meeting_time'],'start_month'=>$startMonth.'-01','months'=>$months];
                $extra['meeting_day']=(int)$record['meeting_day']; $extra['meeting_time']=(string)$record['meeting_time'];
            }
            // One client a day: a new or changed meeting date must be free — no other client's monthly meeting or shoot
            // that day (and, for a date that repeats every month, no other client on the same day of the month).
            $meetingDayChanged=$meetingOverride!==null || ($extra['meeting_day']!==null && (!$record || (int)$extra['meeting_day']!==(int)($record['meeting_day']??0)));
            if ($meetingDayChanged && $meetingDate!=='') {
                $clashes=meeting_day_clashes($meetingDate,$meetingOverride===null,$id);
                if ($clashes) throw new InvalidArgumentException('This meeting date is not available (one client a day). Already booked: '.implode('; ',$clashes).'. Please choose another date.');
            }
            $meetingMode=(string)($_POST['meeting_mode']??'live');
            $extra['meeting_mode']=in_array($meetingMode,['live','google_meet','phone','zoom'],true)?$meetingMode:'live';
            $extra['meeting_place']=optional_text('meeting_place',2048);
        }
        if (isset($_POST['client_profile'])) {
            $industry = array_key_exists('industry', $_POST) ? optional_text('industry',60) : ($record['industry'] ?? '');
            $clientEmail=optional_text('email',254);
            if ($clientEmail!=='' && !filter_var($clientEmail,FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('Enter a valid client email address.');
            // Services list: Digital Marketing services ticked on the form + Website / App / Software / Printing from the categories.
            $services=$marketingMode && is_array($_POST['services']??null)?array_filter($_POST['services'],'is_string'):[];
            foreach (CLIENT_CATEGORY_SERVICE_TAGS as $categoryKey=>$tag) if (in_array($categoryKey,$categories,true)) $services[]=$tag;
            $extra['services']=implode(',',array_intersect(array_keys(CLIENT_SERVICES),$services));
            $postedStatus = $_POST['client_status'] ?? null;
            if (is_string($postedStatus) && isset(CLIENT_STATUSES[$postedStatus])) $extra['client_status'] = $postedStatus;
            // Account manager / lead department are no longer on the form: keep what was saved unless a value is posted.
            $accountManager=isset($_POST['account_manager_id'])?null:($record['account_manager_id']??null); if (($_POST['account_manager_id']??'')!=='') { $accountManager=positive_id($_POST['account_manager_id']); if (!in_array($accountManager,array_map('intval',array_column($managerOptions,'id')),true)) throw new InvalidArgumentException('Choose a valid account manager.'); }
            $leadDepartment=isset($_POST['lead_department_id'])?null:($record['lead_department_id']??null); if (($_POST['lead_department_id']??'')!=='') { $leadDepartment=positive_id($_POST['lead_department_id']); if (!one('SELECT id FROM departments WHERE id=? AND is_active=1',[$leadDepartment])) throw new InvalidArgumentException('Choose a valid lead department.'); }
            $extra+=['client_purpose'=>$clientPurpose,'industry'=>$industry,'contact_person'=>optional_text('contact_person',150),'contact_designation'=>optional_text('contact_designation',150),'whatsapp'=>optional_text('whatsapp',30),'email'=>$clientEmail,'city'=>optional_text('city',100),'gst_number'=>optional_text('gst_number',30),'address'=>optional_text('address',500),'account_manager_id'=>$accountManager,'lead_department_id'=>$leadDepartment,'team_notes'=>optional_text('team_notes',5000)];
            if (is_string($_POST['billing_cycle'] ?? null) && isset(CLIENT_BILLING[$_POST['billing_cycle']])) {
                $extra['billing_cycle'] = $_POST['billing_cycle'];
            }
        }
        if (array_key_exists('billing_status', $_POST)) {
            $extra['billing_status'] = client_billing_status($_POST['billing_status']);
        }
        if (isset($_POST['client_billing_entries'])) {
            $entries = client_billing_entries_input($_POST['billing_entries'] ?? []);
            $extra['billing_entries'] = $entries ? json_encode($entries, JSON_THROW_ON_ERROR) : null;
        }
        $totalInput=$_POST['payment_total']??$_POST['payment_total_quote']??($record['payment_total']??'0');
        if ($totalInput==='') $totalInput='0';
        $total=money_cents($totalInput);
        $extra['payment_total']=decimal_money($total);
        $payments=$websiteMode?[]:($_POST['payments']??[]); $newPayments=[];
        if (!is_array($payments) || count($payments)>100) throw new InvalidArgumentException('Add up to 100 payments at a time.');
        $requestKey=$_POST['payment_request_key']??'';
        foreach ($payments as $payment) {
            if (!is_array($payment)) throw new InvalidArgumentException('Invalid payment entry.');
            if (($payment['amount']??'')==='' && ($payment['date']??'')==='') continue;
            if (!is_string($requestKey) || !preg_match('/^[a-f0-9]{32}$/D',$requestKey)) throw new InvalidArgumentException('Refresh the payment form and try again.');
            $amount=money_cents($payment['amount']??'');
            if (!$amount) throw new InvalidArgumentException('Payment must be greater than zero.');
            $newPayments[]=['date'=>date_input('date',$payment),'amount'=>decimal_money($amount),'key'=>$requestKey.'-'.count($newPayments)];
        }
        db()->beginTransaction();
        if ($id) {
            $lockedClient=one('SELECT starting_date,ending_date FROM clients WHERE id=? AND deleted_at IS NULL FOR UPDATE',[$id]);
            if (!$lockedClient) throw new InvalidArgumentException('Client is no longer available.');
            if ($websiteMode && $extra['starting_date'] && $lockedClient['ending_date'] && $extra['starting_date']!==$lockedClient['starting_date'] && $extra['starting_date']>$lockedClient['ending_date']) {
                throw new InvalidArgumentException('Starting date cannot be after the saved ending date. Use Normal to edit the ending date.');
            }
        }
        $logo='';
        $file=$_FILES['client_logo']??null;
        if ($file && $file['error']!==UPLOAD_ERR_NO_FILE) {
            if ($file['error']!==UPLOAD_ERR_OK || $file['size']>50*1024*1024) { throw new InvalidArgumentException('Choose a PNG, JPG or WebP logo under 50 MB.'); }
            $mime=(new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
            $extension=['image/png'=>'png','image/jpeg'=>'jpg','image/webp'=>'webp'][$mime] ?? null;
            if (!$extension || !getimagesize($file['tmp_name'])) { throw new InvalidArgumentException('Choose a valid PNG, JPG or WebP image.'); }
            $directory=dirname(__DIR__).'/uploads/photos';
            if (!is_dir($directory) && !mkdir($directory,0700,true) && !is_dir($directory)) { throw new InvalidArgumentException('Unable to create uploads/photos. Check the folder permissions.'); }
            if (!is_writable($directory)) { throw new InvalidArgumentException('uploads/photos is not writable by PHP. Check the folder permissions.'); }
            $logo='uploads/photos/'.bin2hex(random_bytes(16)).'.'.$extension;
            $savedFile=dirname(__DIR__).'/'.$logo;
            if (!move_uploaded_file($file['tmp_name'],$savedFile)) { throw new InvalidArgumentException('The logo could not be stored. Check uploads/photos permissions and try a PNG, JPG or WebP under 50 MB.'); }
        }
        if ($id) {
            $extra['client_name']=$name;
            $extra['website_url']=$website;
            if ($savedFile!==null) $extra['logo_path']=$logo;
        } else {
            query('INSERT INTO clients (client_name,website_url,logo_path,created_by) VALUES (?,?,?,?)',[$name,$website,$logo,$user['id']]);
            $id=(int)db()->lastInsertId();
        }
        if ($loginName!=='') {
            $loginId=$record['user_id']??null;
            if ($loginId) {
                query("UPDATE users SET username=?,full_name=? WHERE id=? AND role='client'",[$loginName,$name,$loginId]);
                if ($loginPassword!=='') query('UPDATE users SET password_hash=?,credential_cipher=? WHERE id=?',[password_hash($loginPassword,PASSWORD_DEFAULT),credential_encrypt($loginPassword),$loginId]);
            } else {
                query("INSERT INTO users (full_name,username,password_hash,credential_cipher,role,account_status,must_change_password,created_by) VALUES (?,?,?,?,'client','active',0,?)",[$name,$loginName,password_hash($loginPassword,PASSWORD_DEFAULT),credential_encrypt($loginPassword),$user['id']]);
                $loginId=(int)db()->lastInsertId();
                query('UPDATE clients SET user_id=? WHERE id=?',[$loginId,$id]);
            }
        }
        foreach ($newPayments as $payment) {
            $existing=one('SELECT * FROM client_payments WHERE request_key=?',[$payment['key']]);
            if ($existing) {
                if ($existing['deleted_at'] !== null) throw new InvalidArgumentException('Open a new form to record another payment.');
                if ((int)$existing['client_id']!==$id || $existing['payment_date']!==$payment['date'] || $existing['amount']!==$payment['amount']) throw new InvalidArgumentException('This payment form was already submitted. Refresh before adding another payment.');
                continue;
            }
            query('INSERT INTO client_payments (client_id,payment_date,amount,request_key,created_by) VALUES (?,?,?,?,?)',[$id,$payment['date'],$payment['amount'],$payment['key'],$user['id']]);
        }
        $paid=client_paid_amount($id);
        if (money_cents($paid)>$total) throw new InvalidArgumentException('Payments exceed the total payment amount. Increase the total or correct the new payment.');
        $extra['paid_amount']=$paid;
        $assignments=implode(',',array_map(static fn($key)=>$key.'=?',array_keys($extra)));
        query('UPDATE clients SET '.$assignments.' WHERE id=?',array_merge(array_values($extra),[$id]));
        if ($meetingOverride) query("INSERT INTO client_meeting_changes (client_id,meeting_day,meeting_time,start_month,months,reason,status,requested_by,decided_by,decided_at) VALUES (?,?,?,?,?,'Changed on the client form','approved',?,?,NOW())",[$id,$meetingOverride['meeting_day'],$meetingOverride['meeting_time'],$meetingOverride['start_month'],$meetingOverride['months'],$user['id'],$user['id']]);
        if (!$websiteMode) {
            query('DELETE FROM client_social_links WHERE client_id=?',[$id]);
            foreach ($validSocialLinks as $link) {
                query('INSERT INTO client_social_links (client_id,platform_name,url,username,password_cipher) VALUES (?,?,?,?,?)',[$id,$link['platform'],$link['url'],$link['username'],$link['cipher']]);
            }
        }
        if (isset($_POST['client_intake'])) client_save_intake($id,$name,$extra['phone'],(int) $user['id']);
        db()->commit();
        flash('Client saved.'.(($_POST['after']??'')==='project'?' Now assign the first task for this client.':'')); redirect(($_POST['after']??'')==='project'?'manager-assign-work.php':'add-client.php');
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        if (!$record) $id=0;
        if ($savedFile && is_file($savedFile)) unlink($savedFile);
        $error=mutation_error($e);
    }
}
$value=static fn($key,$fallback='')=>$_POST[$key]??$record[$key]??$fallback;
$isPost=$_SERVER['REQUEST_METHOD']==='POST';
$savedDevelopment=client_development_services($record??[]);
// Categories and their details: from the form after a failed save, else from the saved client.
$formPosted=$isPost && isset($_POST['client_profile']);
$selectedCategories=$formPosted?array_values(array_intersect(array_keys(CLIENT_CATEGORIES),array_filter((array)($_POST['client_categories']??[]),'is_string'))):client_categories($record??[]);
$websiteCategory=!in_array('digital_marketing',$selectedCategories,true);
$paymentHistoryRequested=isset($_GET['payments']) || isset($_GET['edit_payment']);
$serviceTypes=client_service_types();
$developmentDraft=$formPosted?(array)($_POST['development']??[]):$savedDevelopment;
$developmentValue=static function (string $key,string $field) use ($developmentDraft): string {
    $value=$developmentDraft[$key][$field]??'';
    return is_scalar($value)?(string)$value:'';
};
$savedItems=client_service_items($record??[]);
$itemDraft=static fn(string $group): array=>array_values(array_filter($formPosted?(array)($_POST[$group.'_items']??[]):$savedItems[$group],'is_array'));
$printingDraft=$formPosted?(is_array($_POST['printing']??null)?$_POST['printing']+['received'=>[],'paid'=>[]]:['received'=>[],'paid'=>[]]):client_printing($record??[]);
$guidelineDraft=$formPosted?(array)($_POST['guidelines']??[]):client_guidelines($record??[]);
$selectedServices=$formPosted?(array)($_POST['services']??[]):explode(',',(string)($record['services']??''));
$marketingServices=array_diff_key(CLIENT_SERVICES,array_flip(array_values(CLIENT_CATEGORY_SERVICE_TAGS)));
$clientStatus=$value('client_status','active'); if (!is_string($clientStatus) || !isset(CLIENT_STATUSES[$clientStatus])) $clientStatus='active';
$clientPurpose=(string)$value('client_purpose','project'); if (!in_array($clientPurpose,['project','quotation'],true)) $clientPurpose='project';
$mainBilling = [
    'starting_date'=>$value('starting_date'), 'billing_status'=>$value('billing_status'),
    'amount'=>$value('payment_total',$value('payment_total_quote','0.00')), 'team_notes'=>$value('team_notes'),
];
$billingDraft = isset($_POST['client_billing_entries'])
    ? ($_POST['billing_entries'] ?? [])
    : json_decode($record['billing_entries'] ?? '', true);
$billingEntries = is_array($billingDraft) ? array_values(array_filter($billingDraft, 'is_array')) : [];
$industries = rows("SELECT DISTINCT TRIM(industry) AS industry FROM clients WHERE deleted_at IS NULL AND TRIM(industry)<>'' ORDER BY industry");
$industryValue = $value('industry');
$industryValue = is_string($industryValue) ? $industryValue : '';
$clientName=(string)$value('client_name');
$clientInitials=''; foreach (array_slice(preg_split('/\s+/',trim($clientName)) ?: [],0,2) as $part) $clientInitials.=mb_strtoupper(mb_substr($part,0,1));
$departmentsList=departments();
$savedReference=$id?one('SELECT * FROM client_references WHERE new_client_id=?',[$id]):null;
$savedQuote=$id?one('SELECT quoted_price FROM client_follow_ups WHERE client_id=?',[$id]):null;
$initialVisit=$id?one('SELECT * FROM client_visits WHERE client_id=? AND initial_visit=1',[$id]):null;
$designAssets=$id?client_design_assets($id):[];
$marketingTeam=array_column(client_marketing_team(),null,'id');
$referringClients=array_column(rows('SELECT id,client_name FROM clients WHERE deleted_at IS NULL AND id<>? ORDER BY client_name,id',[$id]),null,'id');
$visitingEmployees=array_column(array_filter($managerOptions,static fn($person)=>$person['role']==='employee'),null,'id');
if ($savedReference && $savedReference['referrer_client_id'] && !isset($referringClients[$savedReference['referrer_client_id']])) {
    $referringClients[$savedReference['referrer_client_id']]=['id'=>$savedReference['referrer_client_id'],'client_name'=>$savedReference['referrer_name']];
}
if ($savedReference && $savedReference['referrer_employee_id'] && !isset($marketingTeam[$savedReference['referrer_employee_id']])) {
    $marketingTeam[$savedReference['referrer_employee_id']]=['id'=>$savedReference['referrer_employee_id'],'full_name'=>$savedReference['referrer_name']];
}
if ($initialVisit && $initialVisit['employee_id'] && !isset($visitingEmployees[$initialVisit['employee_id']])) {
    $visitingEmployees[$initialVisit['employee_id']]=['id'=>$initialVisit['employee_id'],'full_name'=>$initialVisit['employee_name']];
}
$leadSource=$value('lead_source',$savedReference['source']??'');
$referenceName=$value('referrer_name',($savedReference['source']??'')==='reference'?$savedReference['referrer_name']:'');
page_start($record?'Edit client':'Add client','add-client.php'); error_message($error);
?>
<form method="post" enctype="multipart/form-data" class="record-form emp-page cl-page" data-cl-form data-client-category="normal"><?= csrf_field() ?><input type="hidden" name="client_profile" value="1">
<header class="emp-header">
    <div><p class="emp-crumb">Dashboard / Clients / <?= $record?'Edit':'Add' ?></p><h2 class="emp-title"><?= $record?'Edit client':'Add new client' ?></h2><p class="emp-sub">Create a client profile and assign the right team. Fields marked * are required.</p></div>
    <div class="actions">
        <?php if ($record && $user['role'] === 'admin' && empty($user['real_role'])): ?><a class="emp-btn emp-btn-outline" href="client-follow-ups.php?client=<?= $id ?>">Client follow-up</a><?php endif; ?>
        <a class="emp-btn emp-btn-outline" href="add-client.php">← Back to clients</a>
    </div>
</header>
<div class="emp-layout">
<div class="emp-main">
    <section class="emp-card">
        <fieldset class="cl-client-category">
            <legend>Client category *</legend>
            <p class="emp-card-sub">Choose what the client needs — you can pick more than one. Only the matching details and guidelines are shown below.</p>
            <div class="cl-services cl-category-chips">
                <?php foreach (CLIENT_CATEGORIES as $key=>$label): ?><label><input type="checkbox" name="client_categories[]" value="<?= h($key) ?>" <?= in_array($key,$selectedCategories,true)?'checked':'' ?>><span><?= h($label) ?></span></label><?php endforeach; ?>
            </div>
        </fieldset>
    </section>
    <section class="emp-card"><h3>Business details</h3><p class="emp-card-sub">Who the client is and how to reach them</p>
        <div class="emp-grid">
            <label>Business / brand name *<input id="client_name" name="client_name" value="<?= h($clientName) ?>" maxlength="150" placeholder="e.g. Santhi PVC &amp; HDPE Pipes" required data-cl-src="name"></label>
            <label>Adding this client for *<select name="client_purpose" data-client-purpose><option value="project" <?= $clientPurpose==='project'?'selected':'' ?>>Project</option><option value="quotation" <?= $clientPurpose==='quotation'?'selected':'' ?>>For quotation</option></select></label>
            <label>Industry *<input name="industry" list="client-industries" maxlength="60" required value="<?= h($industryValue) ?>" placeholder="Enter or select an industry" data-cl-src="industry"></label>
            <datalist id="client-industries"><?php foreach ($industries as $industry): ?><option value="<?= h($industry['industry']) ?>"></option><?php endforeach; ?></datalist>
            <label>Contact person *<input name="contact_person" maxlength="150" value="<?= h($value('contact_person')) ?>" placeholder="Full name" required></label>
            <label>Designation<input name="contact_designation" maxlength="150" value="<?= h($value('contact_designation')) ?>" placeholder="e.g. Owner, Marketing Head"></label>
            <label>Phone *<input id="phone" name="phone" type="tel" maxlength="30" value="<?= h($value('phone')) ?>" placeholder="98765 43210" required></label>
            <label>WhatsApp number<input name="whatsapp" type="tel" maxlength="30" value="<?= h($value('whatsapp')) ?>" placeholder="Same as phone"></label>
            <label>Email<input name="email" type="email" maxlength="254" value="<?= h($value('email')) ?>" placeholder="client@business.com"></label>
            <label>Website / Instagram<input type="url" id="website_url" name="website_url" value="<?= h($value('website_url')) ?>" placeholder="https://" maxlength="2048"></label>
            <label>City *<input name="city" maxlength="100" value="<?= h($value('city')) ?>" placeholder="e.g. Visakhapatnam" required data-cl-src="city"></label>
            <label>GST number<input name="gst_number" maxlength="30" value="<?= h($value('gst_number')) ?>" placeholder="Optional"></label>
            <label class="emp-full">Address<textarea name="address" maxlength="500" rows="2" placeholder="Office / shop address"><?= h($value('address')) ?></textarea></label>
        </div>
        <div data-website-logo></div>
    </section>

    <section class="emp-card" id="client-intake">
        <h3>Lead source, first meeting &amp; quote</h3>
        <input type="hidden" name="client_intake" value="1">
        <div class="emp-grid">
            <label>How did the lead come in?<select name="lead_source"><option value="">Choose a source</option><?php foreach (CLIENT_LEAD_SOURCES as $key=>$label): ?><option value="<?= h($key) ?>" <?= $leadSource===$key?'selected':'' ?>><?= h($label) ?></option><?php endforeach; ?></select></label>
            <label data-client-lead-source="client"<?= $leadSource==='client'?'':' hidden' ?>>Referring client<select name="referrer_client_id"><option value="">Choose an existing client</option><?= options($referringClients,'client_name',$value('referrer_client_id',$savedReference['referrer_client_id']??'')) ?></select></label>
            <label data-client-lead-source="reference"<?= $leadSource==='reference'?'':' hidden' ?>>Reference name<input name="referrer_name" maxlength="150" value="<?= h(is_string($referenceName)?$referenceName:'') ?>"></label>
            <label data-client-lead-source="marketing"<?= $leadSource==='marketing'?'':' hidden' ?>>Marketing person<select name="referrer_employee_id"><option value=""><?= $marketingTeam?'Choose a marketing employee':'No marketing employees available' ?></option><?= options($marketingTeam,'display_name',$value('referrer_employee_id',$savedReference['referrer_employee_id']??'')) ?></select></label>
            <div class="emp-grid emp-full cl-intake-prices">
                <label>Quoted package price (₹)<input type="number" name="quoted_price" min="0" max="9999999999.99" step="0.01" value="<?= h($value('quoted_price',$savedQuote['quoted_price']??'')) ?>"></label>
                <label>Client agreed package price (₹)<input type="number" id="payment_total_quote" name="payment_total_quote" min="0" max="9999999999.99" step="0.01" placeholder="₹ 0" value="<?= h($value('payment_total_quote',$value('payment_total','0.00'))) ?>"><small>This matches the amount in Billing.</small></label>
            </div>
            <label>Date client asked us to come<input type="date" name="intake_requested_on" value="<?= h($value('intake_requested_on',$initialVisit['requested_on']??'')) ?>"></label>
            <label>Date we visited<input type="date" name="intake_visited_on" value="<?= h($value('intake_visited_on',$initialVisit['visited_on']??'')) ?>"></label>
            <label>Who went to the meeting?<select name="intake_employee_id"><option value="">Choose a team member</option>
                <optgroup label="Marketing team"><?= options($marketingTeam,'display_name',$value('intake_employee_id',$initialVisit['employee_id']??'')) ?></optgroup>
                <optgroup label="Employees"><?= options(array_diff_key($visitingEmployees,$marketingTeam),'full_name',$value('intake_employee_id',$initialVisit['employee_id']??'')) ?></optgroup>
            </select></label>
            <label>Visitor name (manual entry)<input name="intake_visitor_name" maxlength="150" value="<?= h($value('intake_visitor_name',$initialVisit['visitor_name']??'')) ?>"></label>
            <label class="emp-full">Lead notes<textarea name="lead_note" rows="2" maxlength="500"><?= h($value('lead_note',$savedReference['note']??'')) ?></textarea></label>
        </div>
    </section>
    <section class="emp-card" data-client-services data-cl-cats="digital_marketing"<?= in_array('digital_marketing',$selectedCategories,true)?'':' hidden' ?>>
        <div data-normal-services>
            <h3>Digital marketing services *</h3><p class="emp-card-sub">Select everything this client has signed up for</p>
            <div class="cl-services">
                <?php foreach ($marketingServices as $key=>$label): ?><label><input type="checkbox" name="services[]" value="<?= h($key) ?>" <?= in_array($key,$selectedServices,true)?'checked':'' ?>><span><?= h($label) ?></span></label><?php endforeach; ?>
            </div>
        </div>
    </section>

    <?php
    $on=in_array('digital_marketing',$selectedCategories,true);
    $adsDraft=$formPosted?(is_array($_POST['paid_ads']??null)?$_POST['paid_ads']:[]):client_paid_ads($record??[]);
    $adsBudget=is_scalar($adsDraft['monthly_budget']??null)?(string)$adsDraft['monthly_budget']:'';
    $adsRows=array_values(array_filter((array)($adsDraft['entries']??[]),'is_array')) ?: [['date'=>date('Y-m-d')]];
    $adsMonths=$record && !$formPosted?client_paid_ads_months(client_paid_ads($record)):[];
    $adsOn=$formPosted?isset($_POST['paid_ads_on']):client_paid_ads($record??[])['enabled'];
    ?>
    <section class="emp-card cl-ads-card" data-cl-cats="digital_marketing"<?= $on?'':' hidden' ?>>
        <h3>Paid ads <small class="cl-optional">(optional)</small></h3>
        <label class="cl-ads-toggle"><input type="checkbox" name="paid_ads_on" value="1" data-cl-ads-on<?= $adsOn?' checked':'' ?>><span>This client runs paid ads</span></label>
        <p class="emp-card-sub" data-cl-ads-hint<?= $adsOn?'':' hidden' ?>>Enter how many ads the client wants every month and the total amount for them, then add each day you ran an ad — date, platform and amount.</p>
        <fieldset class="cl-plain-fieldset" data-cl-ads data-month="<?= h(date('Y-m')) ?>" data-month-label="<?= h(date('F Y')) ?>"<?= $on && $adsOn?'':' disabled' ?><?= $adsOn?'':' hidden' ?>>
            <div class="emp-grid">
                <?php $adsCount=is_scalar($adsDraft['ad_count']??null)?(string)$adsDraft['ad_count']:''; ?>
                <label>How many ads per month<input name="paid_ads[ad_count]" type="number" min="0" max="100000" step="1" placeholder="e.g. 10" value="<?= h($adsCount==='0'?'':$adsCount) ?>" data-cl-ads-count><small>Example: 10 ads every month</small></label>
                <label>Total amount for these ads per month (₹)<input name="paid_ads[monthly_budget]" type="number" min="0" max="9999999999.99" step="0.01" placeholder="e.g. 20000" value="<?= h($adsBudget==='0.00'?'':$adsBudget) ?>" data-cl-ads-budget><small>Example: ₹20,000 for all 10 ads</small></label>
            </div>
            <div class="cl-print-summary cl-ads-summary">
                <div><span>Total amount</span><strong data-ads-out="budget">₹0</strong></div>
                <div><span>Spent in <?= h(date('F')) ?></span><strong data-ads-out="spent">₹0</strong></div>
                <div class="is-profit"><span>Balance for <?= h(date('F')) ?></span><strong data-ads-out="balance">₹0</strong></div>
                <div><span>Ads run in <?= h(date('F')) ?></span><strong data-ads-out="count">0</strong></div>
                <div><span>Ads left in <?= h(date('F')) ?></span><strong data-ads-out="left">—</strong></div>
            </div>
            <div data-cl-items="paid-ads">
                <h4 class="cl-ads-title">Date-wise paid ads</h4>
                <div class="cl-item-head cl-ads-row"><span>Date</span><span>Platform</span><span>Amount (₹)</span><span>Note</span><span></span></div>
                <div data-cl-item-rows>
                    <?php foreach ($adsRows as $i=>$row): $platform=is_string($row['platform']??null)?$row['platform']:'meta'; ?>
                    <div class="cl-item-row cl-ads-row" data-cl-item-row>
                        <input type="date" name="paid_ads[entries][<?= $i ?>][date]" aria-label="Date" value="<?= h(is_string($row['date']??null)?$row['date']:'') ?>" data-cl-ads-date>
                        <select name="paid_ads[entries][<?= $i ?>][platform]" aria-label="Platform"><?php foreach (CLIENT_AD_PLATFORMS as $pk=>$pl): ?><option value="<?= h($pk) ?>"<?= $platform===$pk?' selected':'' ?>><?= h($pl) ?></option><?php endforeach; ?></select>
                        <input type="number" name="paid_ads[entries][<?= $i ?>][amount]" min="0.01" max="9999999999.99" step="0.01" placeholder="₹ 0" aria-label="Amount" value="<?= h(is_scalar($row['amount']??null)?(string)$row['amount']:'') ?>" data-cl-ads-amount>
                        <input name="paid_ads[entries][<?= $i ?>][note]" maxlength="255" placeholder="e.g. Diwali offer post boost" aria-label="Note" value="<?= h(is_string($row['note']??null)?$row['note']:'') ?>">
                        <button type="button" class="emp-link-btn" data-cl-remove-row aria-label="Remove entry">✕</button>
                    </div>
                    <?php endforeach; ?>
                </div>
                <button type="button" class="emp-link-btn" data-cl-add-row>+ Add paid ad</button>
            </div>
            <?php if (count($adsMonths)>1 || ($adsMonths && $adsMonths[0]['spent'])): ?>
            <div class="table-scroll cl-ads-months"><table>
                <thead><tr><th>Month</th><th>Budget</th><th>Spent</th><th>Balance</th></tr></thead>
                <tbody><?php foreach ($adsMonths as $m): ?><tr><td><?= h(date('F Y',strtotime($m['month'].'-01'))) ?></td><td><?= h(rupees_label($m['budget']/100)) ?></td><td><?= h(rupees_label($m['spent']/100)) ?></td><td class="<?= $m['balance']<0?'fr-neg':'fr-pos' ?>"><?= $m['balance']<0?'Over by ':'' ?><?= h(rupees_label(abs($m['balance'])/100)) ?></td></tr><?php endforeach; ?></tbody>
            </table></div>
            <?php endif; ?>
        </fieldset>
    </section>

    <?php
    // Type list (the MD can grow it from Website Details, or by choosing Other here).
    $typeSelect=static function (string $service,string $name,string $current,string $placeholder) use ($serviceTypes): void {
        $list=$serviceTypes[$service]??[];
        $isOther=$current===CLIENT_OTHER_TYPE;
        ?><select name="<?= h($name) ?>" data-cl-type><option value=""><?= h($placeholder) ?></option><?php
        foreach ($list as $typeName): ?><option value="<?= h($typeName) ?>"<?= $current===$typeName?' selected':'' ?>><?= h($typeName) ?></option><?php endforeach;
        if ($current!=='' && !$isOther && !in_array($current,$list,true)): ?><option value="<?= h($current) ?>" selected><?= h($current) ?></option><?php endif; ?>
        <option value="<?= CLIENT_OTHER_TYPE ?>"<?= $isOther?' selected':'' ?>>Other (type a new one)</option></select><?php
    };
    foreach (CLIENT_DEVELOPMENT_SERVICES as $key=>$serviceLabel):
        $label=CLIENT_CATEGORIES[$key];
        $on=in_array($key,$selectedCategories,true);
        $currentType=$developmentValue($key,'type');
        if ($currentType==='' && !$formPosted && isset($savedDevelopment[$key])) $currentType=client_development_type_label($key,$savedDevelopment[$key]);
        $rateValue=$developmentValue($key,'rate');
        ?>
    <section class="emp-card cl-dev-card" data-cl-cats="<?= h($key) ?>"<?= $on?'':' hidden' ?>>
        <h3><?= h($label) ?> details *</h3>
        <p class="emp-card-sub">Choose the <?= h(strtolower($label)) ?> type, then enter the amount and what the client wants.</p>
        <fieldset class="emp-grid cl-plain-fieldset"<?= $on?'':' disabled' ?>>
            <label><?= h($label) ?> type *<?php $typeSelect($key,'development['.$key.'][type]',$currentType,'Select '.strtolower($label).' type'); ?></label>
            <label data-cl-other-type<?= $currentType===CLIENT_OTHER_TYPE?'':' hidden' ?>>New <?= h(strtolower($label)) ?> type name *<input name="development[<?= h($key) ?>][other_type]" maxlength="100" value="<?= h($developmentValue($key,'other_type')) ?>" placeholder="It will be added to the list"></label>
            <label>Amount (₹)<input name="development[<?= h($key) ?>][rate]" type="number" min="0" max="9999999999.99" step="0.01" value="<?= h($rateValue) ?>" data-cl-amount placeholder="₹ 0"></label>
            <label class="emp-full">Description<textarea name="development[<?= h($key) ?>][description]" maxlength="2000" rows="3" placeholder="<?= $key==='website'?'Pages, features, references…':($key==='software'?'Modules, users, reports…':'Screens, features, platform…') ?>"><?= h($developmentValue($key,'description')) ?></textarea></label>
        </fieldset>
    </section>
    <?php endforeach; ?>

    <?php foreach (['branding'=>'Branding items','other'=>'Other items'] as $group=>$title): $on=in_array($group,$selectedCategories,true); $groupRows=$itemDraft($group) ?: [[]]; ?>
    <section class="emp-card cl-items-card" data-cl-cats="<?= h($group) ?>"<?= $on?'':' hidden' ?>>
        <h3><?= h($title) ?><?= $group==='other'?' *':'' ?></h3>
        <p class="emp-card-sub"><?= $group==='branding'?'Pick what the client needs (logo, visiting cards…), with price and remark.':'Type anything else the client needs — for example “Logo” — with price and remark.' ?></p>
        <fieldset class="cl-plain-fieldset" data-cl-items="<?= h($group) ?>"<?= $on?'':' disabled' ?>>
            <div class="cl-item-head"><span>Item</span><span>Price (₹)</span><span>Remark</span><span></span></div>
            <div data-cl-item-rows>
                <?php foreach ($groupRows as $i=>$row): $itemValue=is_string($row['item']??null)?$row['item']:''; ?>
                <div class="cl-item-row" data-cl-item-row>
                    <?php if ($group==='branding'): ?>
                        <div class="cl-item-name"><?php $typeSelect('branding','branding_items['.$i.'][item]',$itemValue,'Select item'); ?>
                            <input name="branding_items[<?= $i ?>][other_item]" maxlength="100" placeholder="New item name" aria-label="New branding item name" value="<?= h(is_string($row['other_item']??null)?$row['other_item']:'') ?>" data-cl-other-type<?= $itemValue===CLIENT_OTHER_TYPE?'':' hidden' ?>></div>
                    <?php else: ?>
                        <input name="other_items[<?= $i ?>][item]" maxlength="150" placeholder="e.g. Logo" aria-label="Item" value="<?= h($itemValue) ?>">
                    <?php endif; ?>
                    <input name="<?= $group ?>_items[<?= $i ?>][price]" type="number" min="0" max="9999999999.99" step="0.01" placeholder="₹ 0" aria-label="Price" value="<?= h(is_scalar($row['price']??null)?(string)$row['price']:'') ?>" data-cl-amount>
                    <input name="<?= $group ?>_items[<?= $i ?>][remark]" maxlength="1000" placeholder="Remark" aria-label="Remark" value="<?= h(is_string($row['remark']??null)?$row['remark']:'') ?>">
                    <button type="button" class="emp-link-btn" data-cl-remove-row aria-label="Remove item">✕</button>
                </div>
                <?php endforeach; ?>
            </div>
            <button type="button" class="emp-link-btn" data-cl-add-row>+ Add item</button>
        </fieldset>
    </section>
    <?php endforeach; ?>

    <?php $on=in_array('printing',$selectedCategories,true); $pv=static fn(string $k): string=>is_scalar($printingDraft[$k]??null)?(string)$printingDraft[$k]:''; ?>
    <section class="emp-card cl-printing-card" data-cl-cats="printing"<?= $on?'':' hidden' ?>>
        <h3>Printing</h3>
        <p class="emp-card-sub">What the client is printing, the total budget, what we pay the printer, and every payment date-wise.</p>
        <fieldset class="cl-plain-fieldset" data-cl-printing<?= $on?'':' disabled' ?>>
            <div class="emp-grid">
                <label class="emp-full">What to print<textarea name="printing[work]" rows="2" maxlength="2000" placeholder="e.g. 1000 visiting cards, 2 flex banners 6×3 ft"><?= h($pv('work')) ?></textarea></label>
                <label>Printer / vendor name<input name="printing[vendor]" maxlength="150" value="<?= h($pv('vendor')) ?>"></label>
                <span></span>
                <label>Total budget — client pays (₹)<input name="printing[budget]" type="number" min="0" max="9999999999.99" step="0.01" value="<?= h($pv('budget')==='0.00'?'':$pv('budget')) ?>" placeholder="₹ 0" data-cl-print="budget" data-cl-amount></label>
                <label>Our cost — we pay the printer (₹)<input name="printing[cost]" type="number" min="0" max="9999999999.99" step="0.01" value="<?= h($pv('cost')==='0.00'?'':$pv('cost')) ?>" placeholder="₹ 0" data-cl-print="cost"></label>
            </div>
            <div class="cl-print-summary" data-cl-print-summary>
                <div><span>Client paid</span><strong data-out="received">₹0</strong></div>
                <div><span>Still to receive</span><strong data-out="to_receive">₹0</strong></div>
                <div><span>We paid printer</span><strong data-out="paid">₹0</strong></div>
                <div><span>Still to pay</span><strong data-out="to_pay">₹0</strong></div>
                <div class="is-profit"><span>Profit</span><strong data-out="profit">₹0</strong></div>
            </div>
            <div class="cl-print-lists">
                <?php foreach (['received'=>'Money received from client','paid'=>'Money we paid the printer'] as $list=>$listTitle): $listRows=array_values(array_filter((array)($printingDraft[$list]??[]),'is_array')) ?: [[]]; ?>
                <div class="cl-print-list" data-cl-items="print-<?= $list ?>">
                    <h4><?= h($listTitle) ?></h4>
                    <div data-cl-item-rows>
                        <?php foreach ($listRows as $i=>$row): ?>
                        <div class="cl-item-row cl-money-row" data-cl-item-row>
                            <input type="date" name="printing[<?= $list ?>][<?= $i ?>][date]" aria-label="Date" value="<?= h(is_string($row['date']??null)?$row['date']:'') ?>">
                            <input type="number" name="printing[<?= $list ?>][<?= $i ?>][amount]" min="0.01" max="9999999999.99" step="0.01" placeholder="₹ 0" aria-label="Amount" value="<?= h(is_scalar($row['amount']??null)?(string)$row['amount']:'') ?>" data-cl-print="<?= $list ?>">
                            <input name="printing[<?= $list ?>][<?= $i ?>][note]" maxlength="255" placeholder="Note (cash, UPI…)" aria-label="Note" value="<?= h(is_string($row['note']??null)?$row['note']:'') ?>">
                            <button type="button" class="emp-link-btn" data-cl-remove-row aria-label="Remove entry">✕</button>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <button type="button" class="emp-link-btn" data-cl-add-row>+ Add payment</button>
                </div>
                <?php endforeach; ?>
            </div>
        </fieldset>
    </section>

    <?php foreach (CLIENT_GUIDELINE_FIELDS as $service=>$fields): ?>
    <section class="emp-card" id="<?= h($service) ?>-guidelines" data-cl-cats="<?= h($service) ?>"<?= in_array($service,$selectedCategories,true)?'':' hidden' ?>>
        <h3><?= h(CLIENT_CATEGORIES[$service]) ?> guidelines</h3>
        <p class="emp-card-sub">What the team needs to know to build this <?= h(strtolower(CLIENT_CATEGORIES[$service])) ?>.</p>
        <fieldset class="emp-grid cl-plain-fieldset"<?= in_array($service,$selectedCategories,true)?'':' disabled' ?>>
            <?php foreach ($fields as $key=>[$label,$limit]): $gv=$guidelineDraft[$service][$key]??''; ?>
                <label<?= $key==='notes'?' class="emp-full"':'' ?>><?= h($label) ?><textarea name="guidelines[<?= h($service) ?>][<?= h($key) ?>]" rows="2" maxlength="<?= $limit ?>"><?= h(is_string($gv)?$gv:'') ?></textarea></label>
            <?php endforeach; ?>
        </fieldset>
    </section>
    <?php endforeach; ?>
    <?php $domainCats=['digital_marketing','website','mobile_app','software']; $on=(bool)array_intersect($domainCats,$selectedCategories);
    $providerValue=(string)$value('domain_provider'); $providers=['Hostinger','GoDaddy','Other'];
    $accessWithUs=$formPosted?(($_POST['gmb_access_granted']??'')==='1'):!empty($record['gmb_access_granted']); ?>
    <section class="emp-card" id="domain-details" data-cl-cats="<?= h(implode(' ',$domainCats)) ?>"<?= $on?'':' hidden' ?>>
        <h3>Website, domain &amp; GMB</h3>
        <p class="emp-card-sub">Domain name, where it was bought, its login, expiry date, GMB link and who has the access.</p>
        <fieldset class="emp-grid cl-plain-fieldset"<?= $on?'':' disabled' ?>>
            <label>Domain name<input name="domain_name" maxlength="255" value="<?= h($value('domain_name')) ?>" placeholder="example.com"></label>
            <label>Domain purchased from<select name="domain_provider"><option value="">Choose provider</option><?php foreach ($providers as $provider): ?><option value="<?= h($provider) ?>"<?= $providerValue===$provider?' selected':'' ?>><?= h($provider) ?></option><?php endforeach; if ($providerValue!=='' && !in_array($providerValue,$providers,true)): ?><option value="<?= h($providerValue) ?>" selected><?= h($providerValue) ?></option><?php endif; ?></select></label>
            <label>Username<input name="domain_username" maxlength="255" value="<?= h($value('domain_username')) ?>" autocomplete="off"></label>
            <div class="cl-pass-field"><label for="domain_password">Password</label><div class="password-wrapper"><input type="password" id="domain_password" name="domain_password" maxlength="1000" autocomplete="new-password" placeholder="<?= !empty($record['domain_password_cipher'])?'Leave blank to keep saved password':'' ?>"><button type="button" class="password-eye" data-password-toggle="domain_password" aria-controls="domain_password" aria-pressed="false" aria-label="Show password" title="Show password"><?= icon('eye') ?></button></div>
                <?php if (!empty($record['domain_password_cipher'])): ?><details class="simple-details"><summary>View saved password</summary><div class="password-wrapper"><input type="password" id="saved-domain-password" aria-label="Saved domain password" value="<?= h(credential_decrypt($record['domain_password_cipher'])) ?>" readonly><button type="button" class="password-eye" data-password-toggle="saved-domain-password" aria-controls="saved-domain-password" aria-pressed="false" aria-label="Show password" title="Show password"><?= icon('eye') ?></button></div></details><?php endif; ?></div>
            <label>Domain expiry date<input type="date" name="domain_expiry" value="<?= h($value('domain_expiry')) ?>"></label>
            <label>GMB link<input type="url" name="gmb_url" maxlength="2048" value="<?= h($value('gmb_url')) ?>" placeholder="https://"></label>
            <div class="emp-full cl-access-choice" role="radiogroup" aria-label="Who has the access">
                <span>Access is with</span>
                <label><input type="radio" name="gmb_access_granted" value="1"<?= $accessWithUs?' checked':'' ?>> Us</label>
                <label><input type="radio" name="gmb_access_granted" value="0"<?= $accessWithUs?'':' checked' ?>> Client</label>
            </div>
        </fieldset>
    </section>
    <section class="emp-card" id="design-guidelines" data-cl-cats="branding"<?= in_array('branding',$selectedCategories,true)?'':' hidden' ?>>
        <h3>Design guidelines</h3>
        <p class="emp-card-sub">Branding notes for the team. Employees can download the client logo.</p>
        <fieldset class="emp-grid cl-plain-fieldset"<?= in_array('branding',$selectedCategories,true)?'':' disabled' ?>>
            <?php foreach (CLIENT_DESIGN_FIELDS as $key=>[$label,$limit]): ?>
                <label<?= $key==='design_rules'?' class="emp-full"':'' ?>><?= h($label) ?><textarea name="<?= h($key) ?>" rows="2" maxlength="<?= $limit ?>"><?= h($value($key)) ?></textarea></label>
            <?php endforeach; ?>
        </fieldset>
    </section>

    <section class="emp-card" data-client-billing><h3>Billing</h3><p class="emp-card-sub">When the project started and how the client pays</p>
        <?php render_client_billing_fields($mainBilling, '', $clientPurpose === 'project', $websiteCategory || $clientPurpose === 'project'); ?>
        <fieldset class="cl-billing-extras" data-billing-extras>
            <div data-billing-entries>
                <?php foreach ($billingEntries as $index=>$entry) render_client_billing_fields($entry, 'billing_entries['.$index.']'); ?>
            </div>
            <input type="hidden" name="client_billing_entries" value="1">
            <template data-billing-entry-template><?php render_client_billing_fields([], 'billing_entries[__index__]'); ?></template>
            <button type="button" class="emp-link-btn" data-add-billing-entry>+ Add another billing entry</button>
        </fieldset>
    </section>

    <section class="emp-card" data-client-login>
        <h3>Client login</h3>
        <?php if ($login && $user['role']==='admin'): ?>
            <details class="simple-details"><summary>View saved login credentials</summary><dl class="details-list"><dt>Username</dt><dd><?= h($login['username']) ?></dd><dt>Password</dt><dd><?= h(credential_decrypt($login['credential_cipher'])?:'Not recoverable. Set a new password below.') ?></dd></dl></details>
        <?php endif; ?>
        <p class="emp-card-sub">Create a login so the client can view their own profile.</p>
        <div class="emp-grid">
            <label>Username<input name="login_username" minlength="3" maxlength="100" pattern="[A-Za-z0-9._\- ]{3,100}" autocomplete="off" value="<?= h($_POST['login_username']??$login['username']??'') ?>"><small>Use the same spaces when signing in.</small></label>
            <label><?= $login?'New password (leave empty to keep current)':'Password' ?><input type="password" name="login_password" minlength="8" maxlength="72" autocomplete="new-password"></label>
        </div>
    </section>

    <fieldset class="cl-normal-fields" data-normal-only data-project-only<?= $websiteCategory || $clientPurpose==='quotation'?' hidden':'' ?><?= $websiteCategory?' disabled':'' ?>>
    <section class="emp-card" id="monthly-meeting"><h3>Monthly meeting</h3><p class="emp-card-sub">Pick the meeting date — the meeting is on that date every month. It shows in the client’s details and dashboard with a countdown.</p>
        <?php $meetingDayValue=(string)$value('meeting_day',''); $meetingTimeValue=substr((string)$value('meeting_time',''),0,5); $meetingModeValue=(string)$value('meeting_mode','live');
        // The date box shows the next usual meeting date (this month's, or next month's if it has passed).
        $meetingDateValue=(string)($_POST['meeting_date']??'');
        if ($meetingDateValue==='' && !isset($_POST['meeting_date']) && $meetingDayValue!=='') {
            $mDayInt=(int)$meetingDayValue; $mMonth=new DateTimeImmutable('first day of this month');
            $mDate=$mMonth->format('Y-m-').sprintf('%02d',min($mDayInt,(int)$mMonth->format('t')));
            if ($mDate<date('Y-m-d')) { $mMonth=$mMonth->modify('+1 month'); $mDate=$mMonth->format('Y-m-').sprintf('%02d',min($mDayInt,(int)$mMonth->format('t'))); }
            $meetingDateValue=$mDate;
        } ?>
        <div class="emp-grid">
            <label>Meeting date<input type="date" name="meeting_date" value="<?= h($meetingDateValue) ?>" data-cl-meeting-day><small>Repeats every month on this date. Leave empty for no monthly meeting.</small></label>
            <label>Meeting time<input type="time" name="meeting_time" value="<?= h($meetingTimeValue) ?>" data-cl-meeting-time></label>
            <label>How you will meet<select name="meeting_mode"><?php foreach (['live'=>'Live meeting','google_meet'=>'Google Meet','phone'=>'Phone call','zoom'=>'Zoom'] as $k=>$l): ?><option value="<?= $k ?>" <?= $meetingModeValue===$k?'selected':'' ?>><?= h($l) ?></option><?php endforeach; ?></select></label>
            <label>Place / meeting link<input name="meeting_place" maxlength="2048" value="<?= h($value('meeting_place')) ?>" placeholder="e.g. Our office, or https://meet.google.com/…"></label>
        </div>
        <p class="emp-card-sub" data-cl-meeting-preview aria-live="polite"></p>
        <?php if ($record && !empty($record['meeting_day'])):
            $mScope=(string)($_POST['meeting_scope']??'permanent');
            $mMonths=(string)($_POST['meeting_months']??'1'); ?>
        <fieldset class="emp-choice emp-choice-inline" data-cl-meeting-scope data-orig-day="<?= (int)$record['meeting_day'] ?>" data-orig-time="<?= h(substr((string)$record['meeting_time'],0,5)) ?>" hidden>
            <legend>You changed the meeting date / time. How long should it apply?</legend>
            <label><input type="radio" name="meeting_scope" value="permanent" <?= $mScope!=='months'?'checked':'' ?>><span>Permanently (every month from now)</span></label>
            <label><input type="radio" name="meeting_scope" value="months" <?= $mScope==='months'?'checked':'' ?>><span>Only for some months, then back to the usual date</span></label>
            <div class="emp-grid" data-cl-meeting-months<?= $mScope==='months'?'':' hidden' ?>>
                <label>For how many months<input type="number" name="meeting_months" min="1" max="24" step="1" value="<?= h($mMonths) ?>"><small>Counted from the month of the new date.</small></label>
            </div>
            <p class="emp-card-sub" data-cl-meeting-scope-hint></p>
        </fieldset>
        <?php $upcomingMeetings=mm_upcoming($record,6); if ($upcomingMeetings): ?>
        <div class="table-scroll"><table><thead><tr><th>Month</th><th>Meeting date</th><th>Time</th><th></th></tr></thead><tbody>
            <?php foreach ($upcomingMeetings as $m): ?><tr><td><?= h(date('F Y',strtotime($m['date']))) ?></td><td><?= h(date('D, d-m-Y',strtotime($m['date']))) ?></td><td><?= h(mm_time_label($m['time'])) ?></td><td><?= $m['changed']?'<span class="badge client-status is-on_hold">Changed · '.h(mm_scope_label($m['change'])).'</span>':'<small>Usual date</small>' ?></td></tr><?php endforeach; ?>
        </tbody></table></div>
        <?php endif; ?>
        <p class="emp-card-sub cl-meeting-link"><a href="client-monthly-meeting.php?client=<?= (int)$record['id'] ?>">Move one meeting, undo a change, or see client requests →</a></p><?php endif; ?>
    </section>

    <details class="cl-more"<?= $record?' open':'' ?>><summary><span>More details (optional)</span><small>Client type, contract dates, domain &amp; GMB, social logins, monthly work and payments</small></summary>
    <section class="emp-card"><h3>Contract</h3>
        <div class="emp-grid">
            <label>Type of client<select name="client_type"><?= options([['id'=>'premium','name'=>'Premium'],['id'=>'non-premium','name'=>'Non-premium']],'name',$value('client_type','non-premium')) ?></select></label>
            <label>Ending date<input id="ending_date" name="ending_date" type="date" value="<?= h($value('ending_date')) ?>"></label>
            <label>Project age<input value="<?= h(project_age($value('starting_date') ?: null)) ?>" readonly class="emp-soft"></label>
        </div>
    </section>
    <section class="panel form-section"><h2>GMB login &amp; social media</h2><div class="fields">
<div class="field"><label for="gmb_username">GMB login username / email</label><input id="gmb_username" name="gmb_username" maxlength="255" value="<?= h($value('gmb_username')) ?>"></div>
<div class="field"><label for="gmb_password">GMB password</label><div class="password-wrapper"><input type="password" id="gmb_password" name="gmb_password" autocomplete="new-password" placeholder="Leave blank to keep saved password"><button type="button" class="password-eye" data-password-toggle="gmb_password" aria-controls="gmb_password" aria-pressed="false" aria-label="Show password" title="Show password"><?= icon('eye') ?></button></div><?php if (!empty($record['gmb_password_cipher'])): ?><details class="simple-details"><summary>View saved GMB password</summary><div class="password-wrapper"><input type="password" id="saved-gmb-password" value="<?= h(credential_decrypt($record['gmb_password_cipher'])) ?>" readonly><button type="button" class="password-eye" data-password-toggle="saved-gmb-password" aria-controls="saved-gmb-password" aria-pressed="false" aria-label="Show password" title="Show password"><?= icon('eye') ?></button></div></details><?php endif; ?></div>
<div class="field full social-access-grid">
<div class="sa-head"><label>Social media links</label><p class="help">Enter a platform name and its URL. Add as many as needed.</p></div><div id="social-link-rows"><?php
$savedSocialLinks=$id?rows('SELECT id,platform_name AS platform,url,username,password_cipher FROM client_social_links WHERE client_id=? ORDER BY id',[$id]):[];
$savedSocialPasswords=array_column($savedSocialLinks,'password_cipher','id');
$socialDraft=$_POST['social_links']??$savedSocialLinks;
if (!is_array($socialDraft)) $socialDraft=[];
if (!$socialDraft) $socialDraft=[['platform'=>'','url'=>'']];
foreach ($socialDraft as $index=>$link): if (!is_array($link)) continue; $savedSocialPassword=$savedSocialPasswords[(int)($link['id']??0)]??null; ?>
<div class="fields repeat-row social-link-row">
<div class="field"><label>Platform<select name="social_links[<?= (int)$index ?>][platform]"><option value="">Choose platform</option><?php $platforms=['Instagram','Facebook','YouTube','LinkedIn','Pinterest','Twitter','Quora','Other']; foreach ($platforms as $platform): ?><option value="<?= h($platform) ?>" <?= ($link['platform']??'')===$platform?'selected':'' ?>><?= h($platform) ?></option><?php endforeach; if (!empty($link['platform'])&&!in_array($link['platform'],$platforms,true)): ?><option selected value="<?= h($link['platform']) ?>"><?= h($link['platform']) ?></option><?php endif; ?></select></label></div>
<div class="field"><label>Social media URL<input type="url" name="social_links[<?= (int)$index ?>][url]" maxlength="2048" placeholder="https://" value="<?= h($link['url']??'') ?>"></label></div>
<input type="hidden" name="social_links[<?= (int)$index ?>][id]" value="<?= (int)($link['id']??0) ?>">
<div class="field"><label>Username<input name="social_links[<?= (int)$index ?>][username]" maxlength="255" value="<?= h($link['username']??'') ?>" autocomplete="off"></label></div>
<div class="field"><label for="social-password-<?= (int)$index ?>">Password</label><div class="password-wrapper"><input type="password" id="social-password-<?= (int)$index ?>" name="social_links[<?= (int)$index ?>][password]" maxlength="1000" autocomplete="new-password" placeholder="••••••"><button type="button" class="password-eye" data-password-toggle="social-password-<?= (int)$index ?>" aria-controls="social-password-<?= (int)$index ?>" aria-pressed="false" aria-label="Show password" title="Show password"><?= icon('eye') ?></button></div>
<?php if ($savedSocialPassword!==null): ?><details class="simple-details"><summary>View saved password</summary><div class="password-wrapper"><input type="password" id="saved-social-password-<?= (int)$index ?>" aria-label="Saved social media password" value="<?= h(credential_decrypt($savedSocialPassword)) ?>" readonly autocomplete="off"><button type="button" class="password-eye" data-password-toggle="saved-social-password-<?= (int)$index ?>" aria-controls="saved-social-password-<?= (int)$index ?>" aria-pressed="false" aria-label="Show password" title="Show password"><?= icon('eye') ?></button></div></details><?php endif; ?>
</div>
<button type="button" class="secondary" data-remove-row>Remove</button></div>
<?php endforeach; ?></div><button type="button" class="secondary" data-add-row="social">+ Add social media link</button></div>
</div></section>
<section class="panel form-section"><h2><span class="section-number">2</span> Work to deliver each month</h2><p class="help">Enter how many of each item you need to create. Use 0 if it is not included.</p><div class="fields">
<?php foreach (['monthly_reels'=>'Reels','monthly_posters'=>'Posters','monthly_carousels'=>'Carousels','monthly_blogs'=>'Blogs'] as $key=>$label): ?><div class="field"><label for="<?= $key ?>"><?= $label ?> per month</label><input type="number" min="0" max="1000000" step="1" id="<?= $key ?>" name="<?= $key ?>" value="<?= h($value($key,0)) ?>" required></div><?php endforeach; ?>
<div class="field full"><label for="monthly_work_remark">Remark</label><textarea id="monthly_work_remark" name="monthly_work_remark" rows="3" maxlength="5000"><?= h($value('monthly_work_remark')) ?></textarea></div>
</div></section>
<section class="panel form-section"><h2><span class="section-number">3</span> Payments</h2>
<div class="money-summary"><div class="money-card"><span>Total amount</span><strong id="total-preview"><?= h(money_label($record['payment_total']??0)) ?></strong></div><div class="money-card"><span>Received so far</span><strong id="paid-preview"><?= h(money_label($record['paid_amount']??0)) ?></strong></div><div class="money-card highlight"><span>Still to receive</span><strong id="remaining-preview" data-paid="<?= h($record['paid_amount']??0) ?>"><?= h(money_label($record['remaining_amount']??0)) ?></strong></div></div>
<p class="help">Example: ₹10,000 total − ₹2,000 received = ₹8,000 remaining.</p>
<h3>Add money received</h3><p class="help">Enter the date and amount paid by the client. Leave empty if no new payment was received.</p>
<?php if ($record && $user['role']==='admin' && empty($user['real_role'])): ?><p><a href="client-follow-ups.php?client=<?= $id ?>&amp;section=payments#payments">Record a payment with an image</a></p><?php endif; ?>
<input type="hidden" name="payment_request_key" value="<?= h($_POST['payment_request_key']??bin2hex(random_bytes(16))) ?>"><div id="payment-rows"><?php $draft=$_POST['payments']??[['amount'=>'','date'=>'']]; if (!is_array($draft)) $draft=[]; foreach ($draft as $index=>$payment): if (!is_array($payment)) continue; ?><div class="fields repeat-row"><div class="field"><label>Date received<input type="date" name="payments[<?= (int)$index ?>][date]" value="<?= h($payment['date']??'') ?>"></label></div><div class="field"><label>Amount received (₹)<input type="number" name="payments[<?= (int)$index ?>][amount]" min="0.01" max="9999999999.99" step="0.01" placeholder="e.g. 2000" value="<?= h($payment['amount']??'') ?>"></label></div><button type="button" class="secondary" data-remove-row>Remove</button></div><?php endforeach; ?></div>
<button type="button" class="secondary" data-add-row="payment">+ Add another payment</button><p class="help">The totals above include new entries. Click Save client to save them.</p>
</section>
    </details>
    </fieldset>
</div>

<aside class="emp-side">
    <div data-normal-logo>
        <div class="emp-card emp-photo-card" data-client-logo-upload>
            <label class="emp-photo cl-logo"><input type="file" id="client_logo" name="client_logo" accept="image/png,image/jpeg,image/webp" aria-label="Client logo" data-cl-logo><?php if (!empty($record['logo_path'])): ?><img src="client-logo.php?id=<?= (int)$record['id'] ?>" alt="Current logo" data-cl-logo-img><?php else: ?><img alt="" hidden data-cl-logo-img><span class="emp-photo-icon" data-cl-logo-icon>🖼</span><?php endif; ?></label>
            <div class="cl-logo-info"><strong>Client logo</strong><small>PNG, JPG or WebP, transparent background</small></div>
            <button type="button" class="emp-btn emp-btn-outline emp-btn-sm" data-cl-logo-btn>Upload logo</button>
        </div>
    </div>
    <section class="emp-card cl-status-card">
        <p class="emp-label">Client status</p>
        <div class="cl-segment" role="radiogroup" aria-label="Client status"><?php foreach (CLIENT_STATUSES as $k=>$l): ?><label><input type="radio" name="client_status" value="<?= $k ?>" <?= $clientStatus===$k?'checked':'' ?>><span><?= h($l) ?></span></label><?php endforeach; ?></div>
        <label class="cl-status-remark">Remark<textarea name="status_remark" rows="3" maxlength="1000" placeholder="e.g. Waiting for content from client"><?= h($value('status_remark')) ?></textarea></label>
    </section>
    <section class="emp-idcard cl-card-preview" aria-label="Client card preview">
        <small class="emp-idcard-label">Client card preview</small>
        <div class="emp-idcard-person"><span class="cl-preview-initials" data-cl-out="initials"><?= h($clientInitials ?: '—') ?></span><div><strong data-cl-out="name"><?= h($clientName ?: 'Client name') ?></strong><small><span data-cl-out="industry"><?= h($industryValue ?: 'Industry') ?></span> · <span data-cl-out="city"><?= h($value('city') ?: 'City') ?></span></small></div></div>
        <div class="cl-preview-tags" data-cl-out="services">
            <?php foreach ($selectedCategories as $key): ?><span><?= h(CLIENT_CATEGORIES[$key]) ?></span><?php endforeach; ?>
        </div>
    </section>
    <section class="emp-card emp-actions">
        <button class="emp-btn emp-btn-gold" type="submit"><?= $record?'Save changes':'Save client' ?></button>
        <?php if (admin_scope_allows(admin_scope($user), 'manager-assign-work.php')): ?><button class="emp-btn emp-btn-dark" type="submit" name="after" value="project" data-normal-only data-project-only<?= $websiteCategory || $clientPurpose==='quotation'?' hidden disabled':'' ?>>Save &amp; create project</button><?php endif; ?>
        <a class="emp-btn emp-btn-outline" href="add-client.php">Cancel</a>
    </section>
</aside>
</div>
</form>
<script>
(function () {
    var form = document.querySelector('[data-cl-form]'); if (!form) return;
    var purpose = form.querySelector('[data-client-purpose]');
    var normalSections = form.querySelectorAll('[data-normal-only]');
    var projectRequired = form.querySelectorAll('[data-project-only] [required]');
    var billing = form.querySelector('[data-client-billing]');
    var billingEntries = billing.querySelector('[data-billing-entries]');
    var billingTemplate = billing.querySelector('[data-billing-entry-template]');
    var nextBillingIndex = billingEntries.children.length;
    billing.querySelector('[data-add-billing-entry]').addEventListener('click', function () {
        var row = billingTemplate.content.firstElementChild.cloneNode(true);
        row.querySelectorAll('[name]').forEach(function (field) {
            field.name = field.name.replace('__index__', nextBillingIndex);
        });
        nextBillingIndex++;
        billingEntries.appendChild(row);
        row.querySelector('input').focus();
    });
    billingEntries.addEventListener('click', function (event) {
        var remove = event.target.closest('[data-remove-billing-entry]');
        if (remove) remove.closest('[data-billing-entry]').remove();
    });
    var paymentTotal = form.elements.payment_total;
    var quoteAmount = form.elements.payment_total_quote;
    quoteAmount.value = paymentTotal.value;
    var leadSource = form.elements.lead_source;
    function updateLeadSource() {
        form.querySelectorAll('[data-client-lead-source]').forEach(function (field) {
            var selected = field.dataset.clientLeadSource === leadSource.value;
            field.hidden = !selected;
            field.querySelector('input, select').disabled = !selected;
            field.querySelector('input, select').required = selected;
        });
    }
    leadSource.addEventListener('change', updateLeadSource);
    updateLeadSource();
    var autoBilling = <?= !$record && !$isPost?'true':'false' ?>;
    var catBoxes = Array.from(form.querySelectorAll('input[name="client_categories[]"]'));
    var normalSection = form.querySelector('[data-normal-services]');
    var normalBoxes = Array.from(normalSection.querySelectorAll('input[type="checkbox"]'));
    var paymentHistoryRequested = <?= $paymentHistoryRequested?'true':'false' ?>;
    var category = {get value() { return has('digital_marketing') ? 'normal' : 'website'; }};
    function cats() { return catBoxes.filter(function (b) { return b.checked; }).map(function (b) { return b.value; }); }
    function has(c) { return catBoxes.some(function (b) { return b.checked && b.value === c; }); }
    function rupees(n) { return (n < 0 ? '−₹' : '₹') + Math.abs(n).toLocaleString('en-IN', {maximumFractionDigits: 2}); }
    function updatePaymentHistory() {
        var history = document.getElementById('saved-payments');
        if (history) history.hidden = !has('digital_marketing') && !paymentHistoryRequested && location.hash !== '#saved-payments';
    }
    // Client agreed price (new clients): sum of every amount entered for the chosen categories.
    function updateTotal() {
        if (!autoBilling) return;
        var cents = 0;
        form.querySelectorAll('[data-cl-amount]:enabled').forEach(function (field) { cents += Math.round((Number(field.value) || 0) * 100); });
        var total = cents <= 999999999999 ? (cents / 100).toFixed(2) : '';
        if (paymentTotal.value !== total) { paymentTotal.value = total; paymentTotal.dispatchEvent(new Event('change', {bubbles: true})); }
        quoteAmount.value = paymentTotal.value;
    }
    // Printing: client paid / still to receive / we paid / still to pay / profit.
    function updatePrinting() {
        var box = form.querySelector('[data-cl-printing]'); if (!box) return;
        var sum = function (k) { var t = 0; box.querySelectorAll('[data-cl-print="' + k + '"]').forEach(function (f) { t += Number(f.value) || 0; }); return t; };
        var v = {budget: sum('budget'), cost: sum('cost'), received: sum('received'), paid: sum('paid')};
        v.to_receive = v.budget - v.received; v.to_pay = v.cost - v.paid; v.profit = v.budget - v.cost;
        box.querySelectorAll('[data-out]').forEach(function (el) { el.textContent = rupees(v[el.dataset.out]); });
    }
    // Paid ads: this month's budget, spent, balance and number of ads run.
    function updateAds() {
        var box = form.querySelector('[data-cl-ads]'); if (!box) return;
        var month = box.dataset.month, budget = Number(box.querySelector('[data-cl-ads-budget]').value) || 0, spent = 0, count = 0;
        box.querySelectorAll('[data-cl-item-row]').forEach(function (row) {
            var d = row.querySelector('[data-cl-ads-date]').value, a = Number(row.querySelector('[data-cl-ads-amount]').value) || 0;
            if (d.slice(0, 7) === month && a > 0) { spent += a; count++; }
        });
        var out = function (k) { return box.querySelector('[data-ads-out="' + k + '"]'); };
        out('budget').textContent = rupees(budget); out('spent').textContent = rupees(spent); out('count').textContent = count;
        var planned = Number(box.querySelector('[data-cl-ads-count]').value) || 0;
        if (planned) out('count').textContent = count + ' of ' + planned;
        out('left').textContent = planned ? (count > planned ? 'Over by ' + (count - planned) : planned - count) : '—';
        out('balance').textContent = budget - spent < 0 ? 'Over by ' + rupees(spent - budget) : rupees(budget - spent);
        out('balance').parentElement.classList.toggle('is-over', budget - spent < 0);
    }
    // Paid ads are optional: the budget and entries show only when "This client runs paid ads" is ticked.
    function updateAdsSwitch() {
        var sw = form.querySelector('[data-cl-ads-on]'), box = form.querySelector('[data-cl-ads]'); if (!sw || !box) return;
        var hint = form.querySelector('[data-cl-ads-hint]');
        box.hidden = !sw.checked; if (hint) hint.hidden = !sw.checked;
        box.disabled = !sw.checked || !has('digital_marketing');
    }
    // "Other" in a type list: show the box to type a new name.
    function toggleOther(select) {
        var holder = select.closest('[data-cl-item-row]') || select.closest('fieldset');
        var other = holder && holder.querySelector('[data-cl-other-type]'); if (!other) return;
        other.hidden = select.value !== '<?= CLIENT_OTHER_TYPE ?>';
        var input = other.matches('input') ? other : other.querySelector('input');
        input.required = !other.hidden;
    }
    form.querySelectorAll('.cl-dev-card [data-cl-type]').forEach(function (s) { s.required = true; });
    form.querySelectorAll('[data-cl-type]').forEach(toggleOther);
    var rowCounter = 1000;
    form.addEventListener('click', function (event) {
        var add = event.target.closest('[data-cl-add-row]'), remove = event.target.closest('[data-cl-remove-row]');
        if (add) {
            var list = add.closest('[data-cl-items]').querySelector('[data-cl-item-rows]');
            var row = list.querySelector('[data-cl-item-row]').cloneNode(true), index = rowCounter++;
            row.querySelectorAll('[name]').forEach(function (f) {
                f.name = f.name.replace(/\[\d+\]/, '[' + index + ']');
                if (f.tagName === 'SELECT') f.selectedIndex = 0; else f.value = '';
            });
            row.querySelectorAll('[data-cl-other-type]').forEach(function (o) { o.hidden = true; o.required = false; });
            var adDate = row.querySelector('[data-cl-ads-date]');
            if (adDate) { var t = new Date(); adDate.value = t.getFullYear() + '-' + String(t.getMonth() + 1).padStart(2, '0') + '-' + String(t.getDate()).padStart(2, '0'); }
            list.appendChild(row);
            row.querySelector('input, select').focus();
        } else if (remove) {
            var item = remove.closest('[data-cl-item-row]');
            if (item.parentElement.querySelectorAll('[data-cl-item-row]').length > 1) item.remove();
            else item.querySelectorAll('[name]').forEach(function (f) { if (f.tagName === 'SELECT') f.selectedIndex = 0; else f.value = ''; });
            updateTotal(); updatePrinting(); updateAds();
        }
    });
    function updateServices() {
        var list = cats(), marketing = has('digital_marketing'), isProject = purpose.value === 'project';
        form.querySelectorAll('[data-cl-cats]').forEach(function (section) {
            var on = section.dataset.clCats.split(' ').some(has);
            section.hidden = !on;
            section.querySelectorAll('fieldset.cl-plain-fieldset').forEach(function (f) { f.disabled = !on; });
        });
        updateAdsSwitch();
        normalSections.forEach(function (section) {
            section.hidden = !marketing || (!isProject && section.hasAttribute('data-project-only'));
            section.disabled = !marketing || (section.tagName === 'BUTTON' && section.hidden);
        });
        projectRequired.forEach(function (control) { control.required = marketing && isProject; });
        meetingNeedsTime();
        updatePaymentHistory();
        form.elements.starting_date.required = isProject;
        paymentTotal.required = !marketing || isProject;
        normalBoxes.forEach(function (box) { box.disabled = !marketing; });
        normalBoxes[0].setCustomValidity(marketing && isProject && !normalBoxes.some(function (box) { return box.checked; }) ? 'Select at least one digital marketing service.' : '');
        catBoxes[0].setCustomValidity(list.length ? '' : 'Choose at least one client category.');
        updateTotal();
        updatePrinting();
        updateAds();
    }
    var ph = {name: 'Client name', industry: 'Industry', city: 'City'};
    function out(k) { return form.querySelector('[data-cl-out="' + k + '"]'); }
    function update() {
        form.querySelectorAll('[data-cl-src]').forEach(function (el) {
            var k = el.dataset.clSrc, v = el.value.trim();
            out(k).textContent = v || ph[k];
            if (k === 'name') out('initials').textContent = v.split(/\s+/).filter(Boolean).slice(0, 2).map(function (p) { return p.charAt(0).toUpperCase(); }).join('') || '—';
        });
        var tags = out('services'); tags.textContent = '';
        catBoxes.filter(function (b) { return b.checked; }).forEach(function (cb) { var s = document.createElement('span'); s.textContent = cb.nextElementSibling.textContent; tags.appendChild(s); });
    }
    form.addEventListener('input', function (event) {
        if (event.target === paymentTotal || event.target === quoteAmount) {
            autoBilling = false;
            if (event.target === quoteAmount) paymentTotal.value = quoteAmount.value;
            else quoteAmount.value = paymentTotal.value;
        }
        if (event.target.hasAttribute('data-cl-amount')) updateTotal();
        if (event.target.hasAttribute('data-cl-print')) updatePrinting();
        if (event.target.closest('[data-cl-ads]')) updateAds();
        update();
    });
    form.addEventListener('change', function (event) {
        if (event.target.matches('[data-cl-type]')) toggleOther(event.target);
        if (event.target.matches('[data-cl-ads-on]')) { updateAdsSwitch(); updateAds(); }
        if (['client_categories[]', 'services[]'].includes(event.target.name)) updateServices();
        update();
    });
    // Monthly meeting: a time is needed once a day is chosen.
    var mDay = form.querySelector('[data-cl-meeting-day]'), mTime = form.querySelector('[data-cl-meeting-time]');
    function meetingNeedsTime() { mTime.required = category.value === 'normal' && purpose.value === 'project' && mDay.value !== ''; if (mTime.required && !mTime.value) mTime.value = '11:00'; }
    var dayOf = function () { var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(mDay.value); return m ? +m[3] : 0; };
    mDay.addEventListener('change', meetingNeedsTime);
    purpose.addEventListener('change', updateServices); updateServices();
    document.addEventListener('DOMContentLoaded', updatePaymentHistory);
    window.addEventListener('hashchange', updatePaymentHistory);
    // Preview the next meeting dates, and on edit ask how long a changed date / time applies.
    var mPreview = form.querySelector('[data-cl-meeting-preview]'), mScope = form.querySelector('[data-cl-meeting-scope]');
    var monthName = function (d) { return d.toLocaleDateString('en-IN', {month: 'short', year: 'numeric'}); };
    var ord = function (n) { var s = ['th', 'st', 'nd', 'rd'], v = n % 100; return n + (s[(v - 20) % 10] || s[v] || s[0]); };
    var timeLabel = function (t) { if (!t) return ''; var p = t.split(':'), h = +p[0]; return (h % 12 || 12) + ':' + p[1] + ' ' + (h < 12 ? 'AM' : 'PM'); };
    function meetingPreview() {
        if (!mDay || !mPreview) return;
        var day = dayOf();
        if (!day) { mPreview.textContent = ''; } else {
            var now = new Date(), list = [];
            for (var i = 0; list.length < 3 && i < 4; i++) {
                var d = new Date(now.getFullYear(), now.getMonth() + i, 1), last = new Date(d.getFullYear(), d.getMonth() + 1, 0).getDate();
                d.setDate(Math.min(day, last));
                if (d >= new Date(now.getFullYear(), now.getMonth(), now.getDate())) list.push(d.toLocaleDateString('en-IN', {day: 'numeric', month: 'short', year: 'numeric'}));
            }
            mPreview.textContent = 'Meeting every month on the ' + ord(day) + (mTime.value ? ' at ' + timeLabel(mTime.value) : '') + '. Next: ' + list.join(', ') + '.';
        }
        if (!mScope) return;
        var changed = day && (day !== +mScope.dataset.origDay || mTime.value !== mScope.dataset.origTime);
        mScope.hidden = !changed;
        var some = changed && mScope.querySelector('[name="meeting_scope"][value="months"]').checked;
        mScope.querySelector('[data-cl-meeting-months]').hidden = !some;
        var hint = mScope.querySelector('[data-cl-meeting-scope-hint]');
        if (!some) { hint.textContent = changed ? 'The usual date changes to the ' + ord(day) + ' for all future months.' : ''; return; }
        var start = mDay.value.split('-'), n = Math.max(1, Math.min(24, parseInt(mScope.querySelector('[name="meeting_months"]').value, 10) || 1));
        var from = new Date(+start[0], +start[1] - 1, 1), to = new Date(+start[0], +start[1] - 2 + n, 1), back = new Date(+start[0], +start[1] - 1 + n, 1);
        hint.textContent = (n === 1 ? monthName(from) : monthName(from) + ' – ' + monthName(to)) + ': meeting on the ' + ord(day) + ' at ' + timeLabel(mTime.value) + '. From ' + monthName(back) + ' it goes back to the usual ' + ord(+mScope.dataset.origDay) + ' at ' + timeLabel(mScope.dataset.origTime) + '.';
    }
    if (mDay) { form.addEventListener('change', meetingPreview); form.addEventListener('input', meetingPreview); meetingPreview(); }
    // One client a day: when a meeting date is picked, ask the server if that day is free. If another client has a
    // meeting or a shoot then, show a popup with who is booked and put the date back.
    if (mDay) {
        var mPrev = mDay.value, clientId = new URLSearchParams(location.search).get('id') || '';
        var busyPopup = function (date, clashes) {
            var when = new Date(date + 'T00:00:00').toLocaleDateString('en-IN', {weekday: 'short', day: 'numeric', month: 'short', year: 'numeric'});
            var dlg = document.createElement('dialog'); dlg.className = 'mm-busy';
            var h = document.createElement('h3'); h.textContent = '📅 ' + when + ' is not available';
            var p = document.createElement('p'); p.textContent = 'Only one client a day. That day is already booked for:';
            var ul = document.createElement('ul'); clashes.forEach(function (c) { var li = document.createElement('li'); li.textContent = c; ul.appendChild(li); });
            var ok = document.createElement('button'); ok.type = 'button'; ok.className = 'emp-btn emp-btn-gold'; ok.textContent = 'Choose another date';
            ok.addEventListener('click', function () { dlg.close(); });
            dlg.addEventListener('close', function () { dlg.remove(); mDay.focus(); });
            dlg.append(h, p, ul, ok); document.body.appendChild(dlg);
            if (dlg.showModal) dlg.showModal(); else { alert(h.textContent + '\n' + clashes.join('\n')); dlg.remove(); }
        };
        var checkMeetingDay = function (force) {
            if (!mDay.value || (!force && mDay.value === mPrev)) return;
            var picked = form.querySelector('[name="meeting_scope"]:checked');
            var scope = mScope && !mScope.hidden && picked ? picked.value : 'permanent';
            // Same usual day as before (only the month in the box moved): nothing new to check.
            if (mScope && scope === 'permanent' && dayOf() === +mScope.dataset.origDay) { mPrev = mDay.value; return; }
            var date = mDay.value;
            fetch(location.pathname + '?' + (clientId ? 'id=' + encodeURIComponent(clientId) + '&' : '') + 'meeting_check=' + encodeURIComponent(date) + '&scope=' + scope, {credentials: 'same-origin', cache: 'no-store'})
                .then(function (r) { return r.json(); })
                .then(function (data) {
                    if (mDay.value !== date) return;
                    if (data.ok && data.clashes && data.clashes.length) { busyPopup(date, data.clashes); mDay.value = mPrev; meetingPreview(); }
                    else mPrev = date;
                }).catch(function () {});
        };
        mDay.addEventListener('change', function () { checkMeetingDay(false); });
        form.querySelectorAll('[name="meeting_scope"]').forEach(function (r) { r.addEventListener('change', function () { checkMeetingDay(true); }); });
    }
    var logo = form.querySelector('[data-cl-logo]'), img = form.querySelector('[data-cl-logo-img]'), icon = form.querySelector('[data-cl-logo-icon]');
    form.querySelector('[data-cl-logo-btn]').addEventListener('click', function () { logo.click(); });
    logo.addEventListener('change', function () { var f = logo.files[0]; if (!f) return; img.src = URL.createObjectURL(f); img.hidden = false; if (icon) icon.hidden = true; });
})();
</script>
<?php if ($record):
    $history=rows('SELECT p.*,i.payment_id AS image_id FROM client_payments p LEFT JOIN client_payment_images i ON i.payment_id=p.id
        WHERE p.client_id=? AND p.deleted_at IS NULL ORDER BY p.payment_date,p.id',[$id]);
?>
<section class="panel" id="saved-payments"<?= $websiteCategory && !$paymentHistoryRequested?' hidden':'' ?>>
    <details class="simple-details" open>
        <summary>View saved payments (<?= count($history) ?>)</summary>
        <div class="table-scroll"><table>
            <thead><tr><th>Date received</th><th>Amount received</th><th>Payment image</th><th>Action</th></tr></thead>
            <tbody>
                <?php if (!$history) empty_row(4,'No payments received yet.'); foreach ($history as $payment):
                    $editing = (int) ($_GET['edit_payment'] ?? 0) === (int) $payment['id'];
                    $formId = 'edit-payment-'.$payment['id'];
                ?>
                    <tr>
                        <?php if ($editing): ?>
                            <td><input form="<?= h($formId) ?>" type="date" name="payment_date" aria-label="Date received" value="<?= h($payment['payment_date']) ?>" required></td>
                            <td><input form="<?= h($formId) ?>" type="number" name="amount" aria-label="Amount received" min="0.01" max="9999999999.99" step="0.01" value="<?= h($payment['amount']) ?>" required></td>
                        <?php else: ?>
                            <td><?= h($payment['payment_date']) ?></td><td><?= h(money_label($payment['amount'])) ?></td>
                        <?php endif; ?>
                        <td>
                            <?php if ($payment['image_id']) payment_image_link((int) $payment['id']); ?>
                            <?php if ($editing): ?><input form="<?= h($formId) ?>" type="file" name="payment_image" aria-label="Upload payment image" accept="<?= h(implode(',', array_keys(PAYMENT_IMAGE_TYPES))) ?>"><?php elseif (!$payment['image_id']): ?>—<?php endif; ?>
                        </td>
                        <td>
                            <?php if ($editing): ?>
                                <form id="<?= h($formId) ?>" method="post" enctype="multipart/form-data" action="admin-add-client.php?id=<?= $id ?>&amp;edit_payment=<?= (int) $payment['id'] ?>#saved-payments">
                                    <?= csrf_field() ?><input type="hidden" name="action" value="update_payment"><input type="hidden" name="payment_id" value="<?= (int) $payment['id'] ?>">
                                </form>
                                <button form="<?= h($formId) ?>" class="primary" type="submit">Save</button>
                                <a class="button secondary" href="admin-add-client.php?id=<?= $id ?>#saved-payments">Cancel</a>
                            <?php else: ?>
                                <a class="button secondary" href="admin-add-client.php?id=<?= $id ?>&amp;edit_payment=<?= (int) $payment['id'] ?>#saved-payments">Edit</a>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table></div>
    </details>
</section>
<?php endif; ?>
<script src="assets/js/records.js?v=<?= filemtime(__DIR__.'/../assets/js/records.js') ?>" defer></script><?php page_end(); ?>
