<?php
require_once 'config.php';
requireLogin();

header('Content-Type: application/json');

$input = json_decode(file_get_contents('php://input'), true);
$type = $input['type'] ?? 'pdf'; // pdf, docx, xlsx
$title = $input['title'] ?? 'Report';
$content = $input['content'] ?? '';
$data = $input['data'] ?? [];

$reports_dir = __DIR__ . '/reports/';
$filename = 'report_' . uniqid() . '_' . date('Ymd_His');

try {
    switch ($type) {
        case 'pdf':
            $filename .= '.pdf';
            $filepath = $reports_dir . $filename;
            generatePDF($filepath, $title, $content);
            break;
            
        case 'docx':
            $filename .= '.docx';
            $filepath = $reports_dir . $filename;
            generateWord($filepath, $title, $content);
            break;
            
        case 'xlsx':
            $filename .= '.xlsx';
            $filepath = $reports_dir . $filename;
            generateExcel($filepath, $title, $data);
            break;
            
        default:
            throw new Exception('Invalid file type');
    }
    
    echo json_encode([
        'success' => true,
        'filename' => $filename,
        'filepath' => 'reports/' . $filename,
        'download_url' => 'download_file.php?file=' . urlencode($filename)
    ]);
    
} catch (Exception $e) {
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage()
    ]);
}

function generatePDF($filepath, $title, $content) {
    // Simple PDF generation without external library
    $pdf_content = "%PDF-1.4\n";
    $pdf_content .= "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n";
    $pdf_content .= "2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n";
    $pdf_content .= "3 0 obj\n<< /Type /Page /Parent 2 0 R /Resources 4 0 R /MediaBox [0 0 612 792] /Contents 5 0 R >>\nendobj\n";
    $pdf_content .= "4 0 obj\n<< /Font << /F1 << /Type /Font /Subtype /Type1 /BaseFont /Helvetica >> >> >>\nendobj\n";
    
    $text = "BT\n/F1 18 Tf\n50 750 Td\n(" . addslashes($title) . ") Tj\nET\n";
    $text .= "BT\n/F1 12 Tf\n50 720 Td\n(" . addslashes(substr($content, 0, 500)) . ") Tj\nET\n";
    
    $pdf_content .= "5 0 obj\n<< /Length " . strlen($text) . " >>\nstream\n" . $text . "\nendstream\nendobj\n";
    $pdf_content .= "xref\n0 6\n0000000000 65535 f\n0000000009 00000 n\n0000000056 00000 n\n0000000115 00000 n\n0000000214 00000 n\n0000000304 00000 n\n";
    $pdf_content .= "trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n" . strlen($pdf_content) . "\n%%EOF";
    
    // Save to Inbox/Chat folder
    $inbox_path = '/home/kali/Desktop/Inbox/Chat/' . basename($filepath);
    file_put_contents($inbox_path, $pdf_content);
    
    // Also save to reports for backward compatibility
    file_put_contents($filepath, $pdf_content);
}

function generateWord($filepath, $title, $content) {
    // Simple DOCX structure
    $zip = new ZipArchive();
    
    // Save to Inbox/Chat folder
    $inbox_path = '/home/kali/Desktop/Inbox/Chat/' . basename($filepath);
    
    if ($zip->open($inbox_path, ZipArchive::CREATE) !== TRUE) {
        throw new Exception('Cannot create DOCX file');
    }
    
    // [Content_Types].xml
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
    
    // _rels/.rels
    $zip->addFromString('_rels/.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>');
    
    // word/document.xml
    $doc = '<?xml version="1.0"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>';
    $doc .= '<w:p><w:r><w:t>' . htmlspecialchars($title) . '</w:t></w:r></w:p>';
    $doc .= '<w:p><w:r><w:t>' . htmlspecialchars($content) . '</w:t></w:r></w:p>';
    $doc .= '</w:body></w:document>';
    $zip->addFromString('word/document.xml', $doc);
    
    $zip->close();
    
    // Also save to reports for backward compatibility
    copy($inbox_path, $filepath);
}

function generateExcel($filepath, $title, $data) {
    // Simple CSV format (Excel can open it)
    $csv_file = str_replace('.xlsx', '.csv', $filepath);
    
    // Save to Inbox/Chat folder
    $inbox_csv = '/home/kali/Desktop/Inbox/Chat/' . basename($csv_file);
    $fp = fopen($inbox_csv, 'w');
    
    fputcsv($fp, [$title]);
    fputcsv($fp, []);
    
    if (!empty($data) && is_array($data)) {
        foreach ($data as $row) {
            if (is_array($row)) {
                fputcsv($fp, $row);
            } else {
                fputcsv($fp, [$row]);
            }
        }
    }
    
    fclose($fp);
    
    // Rename to xlsx
    $inbox_xlsx = '/home/kali/Desktop/Inbox/Chat/' . basename($filepath);
    rename($inbox_csv, $inbox_xlsx);
    
    // Also save to reports for backward compatibility
    copy($inbox_xlsx, $filepath);
}
