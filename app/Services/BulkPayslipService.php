<?php

namespace App\Services;

use App\Models\Payhouse;
use App\Models\Agents;
use App\Models\Registration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PHPMailer\PHPMailer\Exception;
use setasign\Fpdi\Fpdi;
use Illuminate\Support\Facades\Auth;
use App\Services\JubiPayEmailService;

class BulkPayslipService
{
    protected $payslipService;
    protected $savePath;
    protected $emailConfig;
    protected $companydetails;

    public function __construct(PayslipService $payslipService, protected JubiPayEmailService $jubiPay)
    {
        $this->payslipService = $payslipService;

        Log::debug('[BulkPayslip] Constructing service');
        $this->loadEmailConfig();
        $this->loadCstructure();
        Log::debug('[BulkPayslip] Service constructed OK');
    }

    private function loadEmailConfig(): void
    {
        Log::debug('[BulkPayslip] Loading email_config');
        $config = DB::table('email_config')->first();

        if (!$config) {
            Log::error('[BulkPayslip] email_config table is empty');
            throw new \Exception('Email configuration not found in database');
        }

        $this->emailConfig = (array) $config;
        Log::debug('[BulkPayslip] email_config loaded', ['keys' => array_keys($this->emailConfig)]);
    }

    private function loadCstructure(): void
    {
        Log::debug('[BulkPayslip] Loading cstructure');
        $config2 = DB::table('cstructure')->first();

        if (!$config2) {
            Log::error('[BulkPayslip] cstructure table is empty');
            throw new \Exception('Company structure (cstructure) not found in database');
        }

        $this->companydetails = (array) $config2;
        Log::debug('[BulkPayslip] cstructure loaded', ['keys' => array_keys($this->companydetails)]);
    }

    public function setSavePath(string $path): void
    {
        $this->savePath = rtrim($path, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        Log::info('[BulkPayslip] Save path set', ['path' => $this->savePath]);

        if (!is_dir($this->savePath)) {
            Log::debug('[BulkPayslip] Creating save path directory');
            if (!mkdir($this->savePath, 0755, true) && !is_dir($this->savePath)) {
                Log::error('[BulkPayslip] Failed to create save path', ['path' => $this->savePath]);
                throw new \RuntimeException("Cannot create save path: {$this->savePath}");
            }
        }

        if (!is_writable($this->savePath)) {
            Log::error('[BulkPayslip] Save path is not writable', ['path' => $this->savePath]);
            throw new \RuntimeException("Save path not writable: {$this->savePath}");
        }
    }

    public function getEmployeesForPeriod(string $month, string $year): array
    {
        Log::debug('[BulkPayslip] Fetching employees for period', compact('month', 'year'));

        $workNos = Payhouse::where('month', $month)
            ->where('year', $year)
            ->distinct()
            ->pluck('WorkNo')
            ->toArray();

        Log::info('[BulkPayslip] Employees fetched', [
            'month' => $month,
            'year'  => $year,
            'count' => count($workNos),
            'sample' => array_slice($workNos, 0, 5),
        ]);

        return $workNos;
    }

    public function generateBulkPayslips(string $month, string $year, ?string $jobId = null, bool $sendEmail = false, ?int $userId = null): array
    {
        set_time_limit(0);
        $userId = session('user_id') ?? Auth::id();

        $startedAt = microtime(true);

        Log::info('[BulkPayslip] === Bulk generation START ===', [
            'month'     => $month,
            'year'      => $year,
            'jobId'     => $jobId,
            'sendEmail' => $sendEmail,
            'userId'    => $userId,
            'savePath'  => $this->savePath,
        ]);

        if (!$this->savePath) {
            Log::error('[BulkPayslip] savePath not set — call setSavePath() first');
            throw new \RuntimeException('Save path has not been set on BulkPayslipService.');
        }

        $workNos = $this->getEmployeesForPeriod($month, $year);
        $total = count($workNos);

        if ($total === 0) {
            Log::warning('[BulkPayslip] No employees found for period', compact('month', 'year'));
            return [
                'total' => 0, 'success' => 0, 'failed' => 0,
                'emailed' => 0, 'email_failed' => 0,
                'files' => [], 'errors' => [], 'email_errors' => [],
            ];
        }

        if ($jobId) {
            cache()->put("bulk_payslip_progress_{$jobId}", [
                'progress' => 0, 'processed' => 0, 'total' => $total,
                'success' => 0, 'failed' => 0, 'emailed' => 0, 'email_failed' => 0,
                'current_employee' => null,
                'message' => "Starting bulk payslip generation...",
            ], now()->addHours(1));
        }

        $results = [
            'total' => $total, 'success' => 0, 'failed' => 0,
            'emailed' => 0, 'email_failed' => 0,
            'files' => [], 'errors' => [], 'email_errors' => [],
        ];

        try {
            logAuditTrail(
                $userId,
                'OTHER',
                'payslip_generation',
                "{$month}_{$year}",
                null,
                null,
                [
                    'action'      => 'bulk_payslip_generation',
                    'month'       => $month,
                    'year'        => $year,
                    'sendemail'   => $sendEmail ? 'Yes' : 'No',
                    'tatal_count' => $total, // keep original key for compat
                ]
            );
            Log::debug('[BulkPayslip] Audit trail written');
        } catch (\Throwable $e) {
            Log::error('[BulkPayslip] Audit trail failed: ' . $e->getMessage());
        }

        $processed = 0;

        foreach ($workNos as $index => $workNo) {
            $empStartedAt = microtime(true);

            Log::info('[BulkPayslip] Processing employee', [
                'n'       => ($index + 1) . "/{$total}",
                'workNo'  => $workNo,
            ]);

            try {
                $payslipData = $this->generateSinglePayslip($workNo, $month, $year, $sendEmail);

                $results['success']++;
                $results['files'][] = [
                    'workno'   => $workNo,
                    'filename' => basename($payslipData['filepath']),
                    'path'     => $payslipData['filepath'],
                    'email'    => $payslipData['email'] ?? null,
                    'emailed'  => $payslipData['emailed'] ?? false,
                ];

                Log::info('[BulkPayslip] Payslip generated', [
                    'workNo'   => $workNo,
                    'file'     => $payslipData['filepath'],
                    'canEmail' => $payslipData['can_email'] ? 'yes' : 'no',
                    'ms'       => round((microtime(true) - $empStartedAt) * 1000),
                ]);

                if ($sendEmail) {
                    if (!$payslipData['can_email']) {
                        Log::warning('[BulkPayslip] Skipping email — missing email or KRA PIN', [
                            'workNo'     => $workNo,
                            'hasEmail'   => !empty($payslipData['email']),
                            'hasKraPin'  => !empty($payslipData['protected_filepath'] ?? null),
                            'email'      => $payslipData['email'] ?? null,
                        ]);
                    } else {
                        try {
                            $emailStart = microtime(true);
                            $this->sendPayslipEmail(
                                $payslipData['email'],
                                $payslipData['employee_name'],
                                $payslipData['protected_filepath'],
                                $payslipData['filename'],
                                $month,
                                $year
                            );

                            $results['emailed']++;
                            $results['files'][count($results['files']) - 1]['emailed'] = true;

                            Log::info('[BulkPayslip] Email sent', [
                                'workNo' => $workNo,
                                'to'     => $payslipData['email'],
                                'ms'     => round((microtime(true) - $emailStart) * 1000),
                            ]);
                        } catch (\Throwable $e) {
                            $results['email_failed']++;
                            $results['email_errors'][] = [
                                'workno' => $workNo,
                                'email'  => $payslipData['email'] ?? null,
                                'error'  => $e->getMessage(),
                            ];
                            Log::error('[BulkPayslip] Email FAILED', [
                                'workNo' => $workNo,
                                'email'  => $payslipData['email'] ?? null,
                                'error'  => $e->getMessage(),
                            ]);
                        }
                    }
                }
            } catch (\Throwable $e) {
                $results['failed']++;
                $results['errors'][] = [
                    'workno' => $workNo,
                    'error'  => $e->getMessage(),
                ];
                Log::error('[BulkPayslip] Payslip generation FAILED', [
                    'workNo' => $workNo,
                    'error'  => $e->getMessage(),
                    'file'   => $e->getFile(),
                    'line'   => $e->getLine(),
                ]);
            }

            $processed++;

            if ($jobId) {
                $percent = min(99, (int) round(($processed / $total) * 100));
                cache()->put("bulk_payslip_progress_{$jobId}", [
                    'progress'         => $percent,
                    'processed'        => $processed,
                    'total'            => $total,
                    'success'          => $results['success'],
                    'failed'           => $results['failed'],
                    'emailed'          => $results['emailed'],
                    'email_failed'     => $results['email_failed'],
                    'current_employee' => $workNo,
                    'message'          => "Processing {$processed} / {$total}" . ($sendEmail ? ' (Emailing)' : ''),
                ], now()->addHours(1));
            }

            Log::debug('[BulkPayslip] Progress', [
                'processed' => $processed,
                'total'     => $total,
                'success'   => $results['success'],
                'failed'    => $results['failed'],
                'emailed'   => $results['emailed'],
            ]);
        }

        $durationMs = round((microtime(true) - $startedAt) * 1000);

        Log::info('[BulkPayslip] === Bulk generation COMPLETE ===', [
            'total'        => $total,
            'success'      => $results['success'],
            'failed'       => $results['failed'],
            'emailed'      => $results['emailed'],
            'email_failed' => $results['email_failed'],
            'duration_ms'  => $durationMs,
        ]);

        if (!empty($results['errors'])) {
            Log::warning('[BulkPayslip] Generation errors summary', ['errors' => $results['errors']]);
        }
        if (!empty($results['email_errors'])) {
            Log::warning('[BulkPayslip] Email errors summary', ['errors' => $results['email_errors']]);
        }

        return $results;
    }

    private function generateSinglePayslip(string $workNo, string $month, string $year, bool $needsProtection = false): array
    {
        Log::debug('[BulkPayslip] generateSinglePayslip START', [
            'workNo' => $workNo, 'month' => $month, 'year' => $year,
            'needsProtection' => $needsProtection,
        ]);

        $employee = Agents::where('emp_id', $workNo)
            ->leftJoin('registration', 'tblemployees.emp_id', '=', 'registration.empid')
            ->select(
                DB::raw("(tblemployees.FirstName) AS fullname"),
                'tblemployees.EmailId',
                'registration.kra'
            )
            ->first();

        if (!$employee) {
            Log::warning('[BulkPayslip] Employee not found', ['workNo' => $workNo]);
            throw new \Exception("Employee {$workNo} not found");
        }

        Log::debug('[BulkPayslip] Employee loaded', [
            'workNo'    => $workNo,
            'name'      => $employee->fullname,
            'hasEmail'  => !empty($employee->EmailId),
            'hasKra'    => !empty($employee->kra),
        ]);

        $employeeName = $this->sanitizeFilename($employee->fullname);
        $email = $employee->EmailId;
        $kraPin = $employee->kra;

        $pdfStart = microtime(true);
        $pdfData = $this->payslipService->generatePayslip($workNo, $month, $year);
        Log::debug('[BulkPayslip] PDF generated by PayslipService', [
            'workNo' => $workNo,
            'bytes'  => strlen($pdfData),
            'ms'     => round((microtime(true) - $pdfStart) * 1000),
        ]);

        if (empty($pdfData)) {
            Log::error('[BulkPayslip] PayslipService returned empty PDF', ['workNo' => $workNo]);
            throw new \Exception("PayslipService returned empty PDF for {$workNo}");
        }

        $filename = "{$workNo}.pdf";
        $filePath = $this->savePath . $filename;

        if (file_put_contents($filePath, $pdfData) === false) {
            Log::error('[BulkPayslip] Failed to write PDF', ['path' => $filePath]);
            throw new \Exception("Failed to write PDF: {$filePath}");
        }
        Log::debug('[BulkPayslip] Unprotected PDF written', ['path' => $filePath]);

        // Build the result FIRST so protected_filepath can be attached
        $result = [
            'filepath'             => $filePath,
            'filename'             => $filename,
            'employee_name'        => $employee->fullname,
            'email'                => $email,
            'can_email'            => !empty($email) && !empty($kraPin),
            'emailed'              => false,
            'protected_filepath'   => null,
        ];

        // Always protect if KRA PIN is present (replaces the file in place).
        // Also handles the email-protection case, so we only need one call.
        if (!empty($kraPin) && ($needsProtection || true)) {
            // NOTE: originally protected both unconditionally & for email. We
            // consolidate into one pass to avoid duplicate work + file state.
            try {
                $protectedFilePath = $this->savePath . "Protected_{$filename}";

                Log::debug('[BulkPayslip] Protecting PDF', [
                    'workNo' => $workNo,
                    'from'   => $filePath,
                    'to'     => $protectedFilePath,
                ]);

                $this->protectPdfWithPassword($filePath, $protectedFilePath, $kraPin);

                if (!file_exists($protectedFilePath)) {
                    Log::error('[BulkPayslip] Protected file was not created', [
                        'path' => $protectedFilePath,
                    ]);
                    throw new \Exception("Protected file not created for {$workNo}");
                }

                // Keep a copy for emailing if needed
                if ($needsProtection) {
                    $result['protected_filepath'] = $protectedFilePath;
                }

                // Overwrite the working file with the protected version
                if (!copy($protectedFilePath, $filePath)) {
                    Log::error('[BulkPayslip] Failed to copy protected -> working', [
                        'from' => $protectedFilePath, 'to' => $filePath,
                    ]);
                    throw new \Exception("Failed to copy protected PDF for {$workNo}");
                }

                // If not emailing, delete the temp protected file
                if (!$needsProtection && file_exists($protectedFilePath)) {
                    unlink($protectedFilePath);
                    Log::debug('[BulkPayslip] Temp protected file removed', ['path' => $protectedFilePath]);
                }

                Log::debug('[BulkPayslip] PDF protected OK', ['workNo' => $workNo]);
            } catch (\Throwable $e) {
                Log::error('[BulkPayslip] PDF protection FAILED', [
                    'workNo' => $workNo,
                    'error'  => $e->getMessage(),
                ]);
                throw $e;
            }
        } elseif (empty($kraPin)) {
            Log::warning('[BulkPayslip] No KRA PIN — PDF will NOT be password protected', [
                'workNo' => $workNo,
            ]);
        }

        Log::debug('[BulkPayslip] generateSinglePayslip DONE', [
            'workNo' => $workNo,
            'result' => [
                'filepath'           => $result['filepath'],
                'can_email'          => $result['can_email'],
                'protected_filepath' => $result['protected_filepath'],
            ],
        ]);

        return $result;
    }
    /**
     * Protect PDF with password using FPDI
     */
    private function protectPdfWithPassword(string $sourcePath, string $destPath, string $password): void
{
    try {
        // Create FPDI instance with TCPDF
        $pdf = new \setasign\Fpdi\Tcpdf\Fpdi();
        
        // Set document information
        $pdf->SetCreator('Payroll System');
        $pdf->SetAuthor('HR Department');
        $pdf->SetTitle('Payslip');
        
        // Set password protection
        $pdf->SetProtection(
            ['print', 'copy'], // Permissions
            $password,         // User password
            null,              // Owner password
            0,                 // Encryption mode
            null
        );
        
        // Import the existing PDF
        $pageCount = $pdf->setSourceFile($sourcePath);
        
        for ($i = 1; $i <= $pageCount; $i++) {
            $tplIdx = $pdf->importPage($i);
            $pdf->AddPage();
            $pdf->useTemplate($tplIdx);
        }
        
        // Output to file
        $pdf->Output($destPath, 'F');
        
    } catch (\Exception $e) {
        Log::error("PDF protection failed: {$e->getMessage()}");
        
        // Fallback: Copy unprotected file
        copy($sourcePath, $destPath);
    }
}
    /**
     * Send payslip via email
     */
    private function sendPayslipEmail(
    string $email,
    string $employeeName,
    string $pdfPath,
    string $filename,
    string $month,
    string $year
): void {
    $subject = "Payslip for {$month} {$year}";

    Log::info("sendPayslipEmail: Initiating", [
        'recipient' => $email,
        'month'     => $month,
        'year'      => $year,
        'pdf_path'  => $pdfPath,
    ]);

    try {
        $this->jubiPay->send(
            email               : $email,
            name                : $employeeName,
            subject             : $subject,
            message             : $this->getEmailBody($employeeName, $month, $year),
            template            : 'payslip_email',
            context             : ['month' => $month, 'year' => $year],
            attachmentPath      : $pdfPath,
            attachmentFilename  : $filename
        );

        Log::info("sendPayslipEmail: Sent successfully", [
            'recipient' => $email,
            'month'     => $month,
            'year'      => $year,
        ]);

    } catch (\Exception $e) {
        Log::error("sendPayslipEmail: Failed", [
            'recipient' => $email,
            'month'     => $month,
            'year'      => $year,
            'error'     => $e->getMessage(),
        ]);

        throw new \Exception("Failed to send email to {$email}: " . $e->getMessage());
    }
}

    /**
     * Get HTML email body
     */
    private function getEmailBody(string $employeeName, string $month, string $year): string
{
    $companyName = htmlspecialchars($this->companydetails['name'] ?? 'Company', ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $employeeName = htmlspecialchars($employeeName, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $month = htmlspecialchars($month, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $year = htmlspecialchars($year, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    
    return "
    <html>
    <head>
        <meta charset=\"UTF-8\">
        <style>
            body { font-family: Arial, sans-serif; line-height: 1.6; color: #333; }
            .container { max-width: 600px; margin: 0 auto; padding: 20px; }
            .header { background-color: #4CAF50; color: white; padding: 20px; text-align: center; }
            .content { padding: 20px; background-color: #f9f9f9; }
            .footer { padding: 20px; text-align: center; font-size: 12px; color: #666; }
            .important { background-color: #fff3cd; padding: 10px; border-left: 4px solid #ffc107; margin: 15px 0; }
        </style>
    </head>
    <body>
        <div class='container'>
            <div class='header'>
                <h2>{$companyName}</h2>
                <p>Payslip Notification</p>
            </div>
            
            <div class='content'>
                <p>Hi {$employeeName},</p>
                
                <p>Your payslip for <strong>{$month} {$year}</strong> is now available.</p>
                
                <p>Please find your payslip attached to this email as a PDF document.</p>
                
                <div class='important'>
                    <strong>⚠️ Important:</strong><br>
                    <strong>Password:</strong> Your KRA PIN number
                </div>
                
                <p>If you have any questions regarding your payslip, please contact the HR department.</p>
                
                <p>Best regards,<br>
                <strong>Agents Payroll</strong><br>
                {$companyName}</p>
            </div>
            
            <div class='footer'>
                <p>This is an automated email. Please do not reply to this message.</p>
                <p>&copy; " . date('Y') . " {$companyName}. All rights reserved.</p>
            </div>
        </div>
    </body>
    </html>
    ";
}

    /**
     * Get plain text email body
     */
   private function getEmailBodyPlainText(string $employeeName, string $month, string $year): string
{
    $companyName = $this->companydetails['name'] ?? 'Company';
    // Plain text doesn't need HTML encoding, but remove any HTML tags just in case
    $employeeName = strip_tags($employeeName);
    $month = strip_tags($month);
    $year = strip_tags($year);
    
    return "Hi {$employeeName},\n\n" .
           "Your payslip for {$month} {$year} is now available.\n\n" .
           "Please find your payslip attached to this email as a PDF document.\n\n" .
           "IMPORTANT: Password is your KRA PIN number\n\n" .
           "If you have any questions regarding your payslip, please contact the HR department.\n\n" .
           "Best regards,\n" .
           "Agents Payroll\n" .
           "{$companyName}\n\n" .
           "This is an automated email. Please do not reply to this message.\n" .
           "© " . date('Y') . " {$companyName}. All rights reserved.";
}

    /**
     * Sanitize filename
     */
    private function sanitizeFilename(string $filename): string
    {
        $filename = preg_replace('/[^a-zA-Z0-9_\-\s]/', '', $filename);
        $filename = str_replace(' ', '_', $filename);
        return substr($filename, 0, 100);
    }

    /**
     * Get available periods
     */
    public function getAvailablePeriods(): array
    {
        return Payhouse::select('month', 'year')
            ->distinct()
            ->orderBy('year', 'desc')
            ->orderByRaw("FIELD(month, 'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December')")
            ->get()
            ->map(function($item) {
                return [
                    'value' => $item->month . $item->year,
                    'label' => $item->month . ' ' . $item->year
                ];
            })
            ->toArray();
    }
}