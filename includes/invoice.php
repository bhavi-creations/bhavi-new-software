<?php
// Shared helpers for client invoices (invoices.php and invoice-print.php).
require_once __DIR__.'/finance.php';

const INVOICE_STATUSES = ['unpaid' => 'Unpaid', 'paid' => 'Paid', 'cancelled' => 'Cancelled'];
const INVOICE_GST_TYPES = ['none' => 'No GST', 'cgst_sgst' => 'CGST + SGST (same state)', 'igst' => 'IGST (other state)'];
// Quotations are stored in the invoices table with doc_type='quotation'.
const QUOTATION_STATUSES = ['pending' => 'Waiting for client', 'accepted' => 'Accepted by client', 'rejected' => 'Declined', 'converted' => 'Converted to invoice'];
// GST % choices for each service line (0% = no GST on that service).
const INVOICE_GST_RATES = ['0', '5', '12', '18', '28'];

function invoice_company(): array
{
    $info = (array) require __DIR__.'/payment-details.php';
    $info['account_name'] = trim((string) ($info['account_name'] ?? '')) ?: 'Bhavi Creations';
    $info['invoice_prefix'] = trim((string) ($info['invoice_prefix'] ?? '')) ?: 'BHAVI_KKD';
    return $info;
}

/** Indian financial year label for a date, e.g. 2026-11-14 → "2026-27". */
function invoice_fy(string $date): string
{
    $ts = strtotime($date) ?: time();
    $year = (int) date('Y', $ts);
    $start = (int) date('n', $ts) >= 4 ? $year : $year - 1;
    return $start.'-'.substr((string) ($start + 1), -2);
}

/** Next free number in the year, e.g. BHAVI_KKD_2026_28 (invoice) or BHAVI_KKD_QT_2026_5 (quotation). */
function invoice_next_no(string $date, string $docType = 'invoice'): string
{
    $prefix = invoice_company()['invoice_prefix'].($docType === 'quotation' ? '_QT' : '').'_'.date('Y', strtotime($date) ?: time()).'_';
    $max = 0;
    foreach (rows('SELECT invoice_no FROM invoices WHERE invoice_no LIKE ?', [str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $prefix).'%']) as $row) {
        $tail = substr($row['invoice_no'], strlen($prefix));
        if (ctype_digit($tail)) $max = max($max, (int) $tail);
    }
    return $prefix.($max + 1);
}

/** Rupees in words with Indian grouping, e.g. 150000.50 → "One Lakh Fifty Thousand Rupees and Fifty Paise Only". */
function invoice_amount_words($value): string
{
    $cents = (int) round(abs((float) $value) * 100);
    $rupees = intdiv($cents, 100); $paise = $cents % 100;
    $ones = ['', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten', 'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen'];
    $tens = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];
    $two = static fn(int $n): string => $n < 20 ? $ones[$n] : trim($tens[intdiv($n, 10)].' '.$ones[$n % 10]);
    $three = static fn(int $n): string => trim(($n >= 100 ? $ones[intdiv($n, 100)].' Hundred ' : '').$two($n % 100));
    $words = static function (int $n) use ($two, $three): string {
        if ($n === 0) return 'Zero';
        $parts = [];
        foreach ([[10000000, 'Crore'], [100000, 'Lakh'], [1000, 'Thousand']] as [$size, $name]) {
            if ($n >= $size) {
                $chunk = intdiv($n, $size); $n %= $size;
                // Above 99 crore the crore part itself can need lakhs/thousands.
                $parts[] = ($chunk > 999 ? (string) $chunk : ($chunk > 99 ? $three($chunk) : $two($chunk))).' '.$name;
            }
        }
        if ($n) $parts[] = $three($n);
        return implode(' ', $parts);
    };
    return $words($rupees).($rupees === 1 ? ' Rupee' : ' Rupees').($paise ? ' and '.$two($paise).' Paise' : '').' Only';
}

/** Services the Managing Director added for invoice lines (A–Z). */
function invoice_services(): array
{
    try { return rows('SELECT * FROM invoice_services WHERE deleted_at IS NULL ORDER BY name,id'); }
    catch (Throwable $e) { return []; }
}

/** Bank accounts that can be printed on an invoice (default first). */
function invoice_bank_accounts(): array
{
    try { return rows('SELECT * FROM bank_accounts WHERE deleted_at IS NULL ORDER BY is_default DESC,label,id'); }
    catch (Throwable $e) { return []; }
}

/** The bank account for an invoice: the chosen one, else the default, else payment-details.php. */
function invoice_bank_for(?int $bankId): array
{
    $accounts = invoice_bank_accounts();
    foreach ($accounts as $a) if ($bankId && (int) $a['id'] === $bankId) return $a;
    if ($accounts) return $accounts[0];
    $co = invoice_company();
    return ['id' => 0, 'label' => '', 'bank_name' => (string) ($co['bank_name'] ?? ''), 'account_name' => $co['account_name'], 'account_no' => (string) ($co['account_no'] ?? ''), 'ifsc' => (string) ($co['ifsc'] ?? ''), 'branch' => '', 'upi_id' => (string) ($co['upi_id'] ?? '')];
}

/** Short name for a dropdown, e.g. "HDFC Bank · ****9999". */
function invoice_bank_label(array $a): string
{
    $no = (string) $a['account_no'];
    return trim(($a['label'] !== '' ? $a['label'] : $a['bank_name']).($no !== '' ? ' · ****'.substr($no, -4) : ''));
}

function quotation_status_badge(string $status): string
{
    $class = ['accepted' => 'active', 'converted' => 'active', 'pending' => 'on_hold', 'rejected' => 'inactive'][$status] ?? 'on_hold';
    return '<span class="badge client-status is-'.h($class).'">'.h(QUOTATION_STATUSES[$status] ?? 'Waiting for client').'</span>';
}

function invoice_status_badge(string $status): string
{
    $class = ['paid' => 'active', 'unpaid' => 'on_hold', 'cancelled' => 'inactive'][$status] ?? 'on_hold';
    return '<span class="badge client-status is-'.h($class).'">'.h(INVOICE_STATUSES[$status] ?? 'Unpaid').'</span>';
}

/** Validate one optional PDF attachment, or a safe raster image for an invoice. */
function invoice_document_upload(bool $allowImages = false): ?array
{
    $file=$_FILES['document_pdf']??null;
    if ($file===null) return null;
    if (!is_array($file)) throw new InvalidArgumentException('Choose a valid document file.');
    $error=(int)($file['error']??UPLOAD_ERR_NO_FILE);
    if ($error===UPLOAD_ERR_NO_FILE) return null;
    if ($error!==UPLOAD_ERR_OK || !is_uploaded_file((string)($file['tmp_name']??''))) {
        if (in_array($error,[UPLOAD_ERR_INI_SIZE,UPLOAD_ERR_FORM_SIZE],true)) throw new InvalidArgumentException('The document is too large. The maximum size is 20 MB.');
        throw new InvalidArgumentException('Document upload failed. Choose the file again and retry.');
    }
    $path=(string)$file['tmp_name'];
    $size=filesize($path);
    if ($size===false || $size<8 || $size>20*1024*1024) throw new InvalidArgumentException('Choose a document up to 20 MB.');
    $head=file_get_contents($path,false,null,0,1024);
    $detectedMime=(new finfo(FILEINFO_MIME_TYPE))->file($path);
    $isPdf=is_string($head) && strpos($head,'%PDF-')!==false && in_array($detectedMime,['application/pdf','application/octet-stream'],true);
    $imageExtensions=['image/jpeg'=>'jpg','image/png'=>'png','image/gif'=>'gif','image/webp'=>'webp','image/bmp'=>'bmp','image/x-ms-bmp'=>'bmp'];
    if ($isPdf) {
        $mime='application/pdf';
        $extension='pdf';
    } elseif ($allowImages && is_string($detectedMime) && isset($imageExtensions[$detectedMime])) {
        $mime=$detectedMime;
        $extension=$imageExtensions[$detectedMime];
    } else {
        throw new InvalidArgumentException($allowImages ? 'Choose a valid PDF, JPG, PNG, GIF, WEBP, or BMP file.' : 'Choose a valid PDF document.');
    }
    $name=basename(str_replace('\\','/',(string)($file['name']??'document')));
    $stem=pathinfo($name,PATHINFO_FILENAME);
    if ($stem==='' || $stem==='.' || $stem==='..') $stem='document';
    $name=$stem.'.'.$extension;
    if (mb_strlen($name)>255) throw new InvalidArgumentException('The document filename must be 255 characters or fewer.');
    return ['tmp_path'=>$path,'name'=>$name,'size'=>(int)$size,'mime'=>$mime,'extension'=>$extension];
}

/** Save an uploaded or copied document outside direct web access and return its relative path. */
function invoice_document_store(array $file): string
{
    $extension=strtolower((string)($file['extension']??pathinfo((string)($file['source_path']??''),PATHINFO_EXTENSION)));
    if (!in_array($extension,['pdf','jpg','png','gif','webp','bmp'],true)) throw new InvalidArgumentException('This document format cannot be saved.');
    $relativeFolder=$extension==='pdf'?'uploads/pdf':'uploads/photos';
    $folder=dirname(__DIR__).'/'.$relativeFolder;
    if (!is_dir($folder)) throw new InvalidArgumentException('The '.$relativeFolder.' folder is missing on this subdomain. Create it in the hosting File Manager.');
    if (!is_writable($folder)) throw new InvalidArgumentException('The '.$relativeFolder.' folder is not writable by PHP. Check its hosting permissions.');
    if (!is_file($folder.'/.htaccess') && @file_put_contents($folder.'/.htaccess',"Require all denied\n")===false) throw new InvalidArgumentException('The '.$relativeFolder.' folder could not be secured. Check its hosting permissions.');
    $relative=$relativeFolder.'/invoice-'.bin2hex(random_bytes(24)).'.'.$extension;
    $destination=dirname(__DIR__).'/'.$relative;
    $ok=isset($file['tmp_path']) ? @move_uploaded_file((string)$file['tmp_path'],$destination) : false;
    if (!$ok && isset($file['source_path']) && is_file($file['source_path'])) $ok=@copy($file['source_path'],$destination);
    if (!$ok) throw new InvalidArgumentException('The document could not be saved in '.$relativeFolder.'. Check the folder ownership, hosting permissions, and available disk space.');
    return $relative;
}

/** Resolve only files inside the private invoice-document folder. */
function invoice_document_resolve(string $relative): ?string
{
    $relative=str_replace('\\','/',$relative);
    $allowedRoots=['uploads/pdf','uploads/photos','uploads/invoice-documents']; // Last path keeps compatibility with attachments saved by earlier builds.
    $rootRelative=null;
    foreach ($allowedRoots as $candidate) {
        if (str_starts_with($relative,$candidate.'/')) { $rootRelative=$candidate; break; }
    }
    if ($rootRelative===null) return null;
    $root=realpath(dirname(__DIR__).'/'.$rootRelative);
    $path=realpath(dirname(__DIR__).'/'.$relative);
    if (!$root || !$path || !is_file($path) || !str_starts_with(strtolower($path),strtolower(rtrim($root,'/\\').DIRECTORY_SEPARATOR))) return null;
    return $path;
}

function invoice_document_remove(string $relative): void
{
    $path=invoice_document_resolve($relative);
    if ($path) @unlink($path);
}

function invoice_document_copy(string $relative): ?string
{
    $source=invoice_document_resolve($relative);
    if (!$source) return null;
    return invoice_document_store(['source_path'=>$source]);
}
