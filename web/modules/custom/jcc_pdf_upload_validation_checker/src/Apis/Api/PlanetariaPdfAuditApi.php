<?php

namespace Drupal\jcc_pdf_upload_validation_checker\Apis\Api;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\file\FileInterface;
use Drupal\jcc_pdf_upload_validation_checker\Apis\PdfAuditApiInterface;
use GuzzleHttp\ClientInterface;

/**
 * Planetaria PDF accessibility audit API implementation.
 *
 * Backed by the Inquiros PDF Remediation integration API (/api/v1), per the
 * vendor's "Inquiros PDF Remediation: API and Integration Guide" (Oct 2026).
 * Only the validation (audit) half of that API is used here — documents are
 * submitted and polled until a verdict is reached; remediation/fix,
 * translation, webhooks and bulk endpoints are out of scope for this
 * module, which only needs a pass/fail verdict at upload time.
 *
 * The verdict follows the account's Inquiros portal settings: `publishable`
 * (present when strict compliance is on) decides pass/fail, falling back to
 * `compliant`. Per Inquiros, a rule set to "off" is listed but never counts,
 * "warning" counts against compliance but doesn't block publishing, and
 * "critical" counts and blocks. The account must be configured for WCAG 2.2
 * in the portal; this class does not re-derive a verdict from issues.
 */
final class PlanetariaPdfAuditApi implements PdfAuditApiInterface {

  public const ID = 'planetaria';

  private const PRODUCTION_BASE_URL = 'https://pdfchecker.inquiros.io/api/v1';

  private const STAGING_BASE_URL = 'https://staging.pdfchecker.inquiros.io/api/v1';

  private const PRODUCTION_WEB_URL = 'https://pdfchecker.inquiros.io';

  private const STAGING_WEB_URL = 'https://staging.pdfchecker.inquiros.io';

  /**
   * Constructs the PlanetariaPdfAuditApi service.
   *
   * @param \GuzzleHttp\ClientInterface $httpClient
   *   The HTTP client used to communicate with the Planetaria/Inquiros API.
   * @param \Drupal\Core\File\FileSystemInterface $fileSystem
   *   The file system service, used to resolve a local path to upload.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The configuration factory, used to read the Planetaria API key at
   *   request time so config changes take effect without a container rebuild.
   */
  public function __construct(
    private ClientInterface $httpClient,
    private FileSystemInterface $fileSystem,
    private ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getId(): string {
    return self::ID;
  }

  /**
   * Returns the API base URL, honoring the staging environment toggle.
   *
   * Staging keys (e.g. from https://staging.pdfchecker.inquiros.io) are
   * rejected by the production API with 401 API_KEY_ENVIRONMENT, so the
   * configured environment must match the key's own environment.
   */
  private function getBaseUrl(): string {
    $useStaging = (bool) $this->configFactory
      ->get('jcc_pdf_upload_validation_checker.settings')
      ->get('planetaria_use_staging');

    return $useStaging ? self::STAGING_BASE_URL : self::PRODUCTION_BASE_URL;
  }

  /**
   * Builds the hosted dashboard report URL for a given Planetaria scan id.
   *
   * The document id returned by POST /documents doubles as the dashboard's
   * scanId query param; the dashboard lives at the web root (not /api/v1)
   * and also switches between staging/production with the same toggle.
   */
  private function buildReportUrl(string $documentId): string {
    $useStaging = (bool) $this->configFactory
      ->get('jcc_pdf_upload_validation_checker.settings')
      ->get('planetaria_use_staging');
    $webUrl = $useStaging ? self::STAGING_WEB_URL : self::PRODUCTION_WEB_URL;

    return $webUrl . '/?scanId=' . rawurlencode($documentId) . '&page=results';
  }

  /**
   * {@inheritdoc}
   */
  public function audit(FileInterface $file): array {
    $apiKey = trim((string) $this->configFactory
      ->get('jcc_pdf_upload_validation_checker.settings')
      ->get('planetaria_api_key'));

    if ($apiKey === '') {
      $this->markSummary($file, ['Missing planetaria_api_key configuration.'], 'Planetaria API key is missing.');

      return [
        'ok' => FALSE,
        'passed' => FALSE,
        'summary' => 'Planetaria API key is missing.',
        'errors' => ['Missing planetaria_api_key configuration.'],
        'raw' => [],
      ];
    }

    $realPath = $this->fileSystem->realpath($file->getFileUri());
    if (!$realPath || !is_readable($realPath)) {
      $this->markSummary($file, ['The PDF file could not be resolved to a readable local path.'], 'Unable to read PDF from disk.');

      return [
        'ok' => FALSE,
        'passed' => FALSE,
        'summary' => 'Unable to read PDF from disk.',
        'errors' => ['The PDF file could not be resolved to a readable local path.'],
        'raw' => [],
      ];
    }

    try {
      // Step 1: submit the PDF for validation. The API audits automatically
      // on submission; there is no separate "start audit" call like EqualWeb.
      $handle = fopen($realPath, 'rb');

      $submitResponse = $this->httpClient->request(
        'POST',
        $this->getBaseUrl() . '/documents',
        [
          'timeout' => 240,
          'connect_timeout' => 10,
          'http_errors' => FALSE,
          'query' => [
            'filename' => $file->getFilename() ?: basename($realPath),
          ],
          'headers' => [
            'Accept' => 'application/json',
            'Content-Type' => 'application/pdf',
            'Authorization' => 'Bearer ' . $apiKey,
          ],
          'body' => $handle,
        ]
      );

      if (is_resource($handle)) {
        fclose($handle);
      }

      $submitCode = $submitResponse->getStatusCode();
      $submitBody = (string) $submitResponse->getBody();
      $submitJson = json_decode($submitBody, TRUE) ?: [];
      $documentId = (string) ($submitJson['id'] ?? '');

      if ($submitCode !== 202 || $documentId === '') {
        $errors = $this->describeErrorResponse($submitCode, $submitJson, $submitBody);

        $this->markSummary($file, $errors, 'Planetaria submission failed.');

        return [
          'ok' => FALSE,
          'passed' => FALSE,
          'summary' => 'Planetaria submission failed.',
          'errors' => $errors,
          'raw' => ['submit' => $submitJson, 'submit_body' => $submitBody],
          'status_code' => $submitCode,
        ];
      }

      // Step 2: poll until validation finishes.
      $document = [];
      $status = '';
      $maxAttempts = 180;

      for ($attempt = 0; $attempt < $maxAttempts; $attempt++) {
        if ($attempt > 0) {
          sleep(5);
        }

        $pollResponse = $this->httpClient->get(
          $this->getBaseUrl() . '/documents/' . rawurlencode($documentId),
          [
            'timeout' => 240,
            'connect_timeout' => 10,
            'http_errors' => FALSE,
            'headers' => [
              'Accept' => 'application/json',
              'Authorization' => 'Bearer ' . $apiKey,
            ],
          ]
        );

        $pollBody = (string) $pollResponse->getBody();
        $polledJson = json_decode($pollBody, TRUE) ?: [];
        if ($polledJson !== []) {
          $document = $polledJson;
        }
        $status = strtolower((string) ($document['status'] ?? ''));

        if (in_array($status, ['completed', 'error'], TRUE)) {
          break;
        }

        // Keep waiting for intermediate states like: queued, processing.
      }

      if ($status === 'error') {
        $errors = [(string) ($document['message'] ?? 'Planetaria reported a validation error.')];

        $this->markSummary($file, $errors, 'Planetaria validation failed.', $documentId);

        return [
          'ok' => FALSE,
          'passed' => FALSE,
          'summary' => 'Planetaria validation failed.',
          'report_id' => $documentId,
          'report_url' => $this->buildReportUrl($documentId),
          'errors' => $errors,
          'raw' => ['document' => $document],
        ];
      }

      if ($status !== 'completed') {
        $errors = ['Last document status: ' . ($status !== '' ? $status : '[unknown]')];

        $this->markSummary($file, $errors, 'Planetaria validation is still processing.', $documentId);

        return [
          'ok' => TRUE,
          'passed' => FALSE,
          'summary' => 'Planetaria validation is still processing.',
          'report_id' => $documentId,
          'report_url' => $this->buildReportUrl($documentId),
          'errors' => $errors,
          'raw' => ['document' => $document],
        ];
      }

      // Step 3: fetch the issue list for a human-readable breakdown.
      $issuesResponse = $this->httpClient->get(
        $this->getBaseUrl() . '/documents/' . rawurlencode($documentId),
        [
          'timeout' => 240,
          'connect_timeout' => 10,
          'http_errors' => FALSE,
          'headers' => [
            'Accept' => 'application/json',
            'Authorization' => 'Bearer ' . $apiKey,
          ],
          'query' => ['include' => 'issues'],
        ]
      );

      $issuesBody = (string) $issuesResponse->getBody();
      $issuesJson = json_decode($issuesBody, TRUE) ?: [];
      if ($issuesJson !== []) {
        $document = $issuesJson;
      }

      return $this->normalizeDocument($file, $document, $documentId, $this->fetchAccountSeverities($apiKey, $documentId));
    }
    catch (\Throwable $e) {
      $this->markSummary($file, [$e->getMessage()], 'Planetaria request failed.');

      return [
        'ok' => FALSE,
        'passed' => FALSE,
        'summary' => 'Planetaria request failed.',
        'errors' => [$e->getMessage()],
        'raw' => [],
      ];
    }
  }

  /**
   * Builds a readable error list from a non-2xx JSON response.
   */
  private function describeErrorResponse(int $statusCode, array $json, string $body): array {
    $errors = ['HTTP status: ' . $statusCode];

    if (!empty($json['message'])) {
      $errors[] = 'Message: ' . $json['message'];
    }
    if (!empty($json['code'])) {
      $errors[] = 'Code: ' . $json['code'];
    }
    if (empty($json['message']) && empty($json['code'])) {
      $errors[] = 'Response: ' . ($body !== '' ? $body : '[empty response]');
    }

    return $errors;
  }

  /**
   * Fetches account-specific severities (critical/warning/advisory) by rule id.
   *
   * `issues[].severity` on the Document is Inquiros' standard severity and
   * ignores portal settings; only the defect report carries the account's.
   * Best-effort: returns [] on failure so the verdict is never affected.
   */
  private function fetchAccountSeverities(string $apiKey, string $documentId): array {
    try {
      $response = $this->httpClient->get(
        $this->getBaseUrl() . '/documents/' . rawurlencode($documentId) . '/report',
        [
          'timeout' => 60,
          'connect_timeout' => 10,
          'http_errors' => FALSE,
          'headers' => [
            'Accept' => 'application/json',
            'Authorization' => 'Bearer ' . $apiKey,
          ],
        ]
      );
      if ($response->getStatusCode() !== 200) {
        return [];
      }
      $report = json_decode((string) $response->getBody(), TRUE) ?: [];
    }
    catch (\Throwable $e) {
      return [];
    }

    $severities = [];
    foreach ((array) ($report['issues'] ?? []) as $issue) {
      if (is_array($issue) && isset($issue['id'], $issue['accountSeverity'])) {
        $severities[(string) $issue['id']] = (string) $issue['accountSeverity'];
      }
    }

    return $severities;
  }

  /**
   * Formats one Planetaria issue as a single readable line.
   */
  private function formatIssue(array $issue, string $accountSeverity): string {
    $label = (string) ($issue['title'] ?? $issue['description'] ?? 'Issue');
    $criterion = (string) ($issue['wcag22']['criterion'] ?? $issue['wcag']['criterion'] ?? '');
    $pages = array_filter((array) ($issue['pages'] ?? []), 'is_scalar');

    $details = [];
    if ($criterion !== '') {
      $details[] = 'WCAG ' . $criterion;
    }
    if ($accountSeverity !== '') {
      $details[] = $accountSeverity;
    }
    if ($pages !== []) {
      $details[] = (count($pages) === 1 ? 'page ' : 'pages ') . implode(', ', $pages);
    }

    return $details !== [] ? $label . ' [' . implode(', ', $details) . ']' : $label;
  }

  /**
   * Normalize a completed Planetaria Document into the module's result shape.
   *
   * @param array $accountSeverities
   *   Account severity keyed by issue id, from fetchAccountSeverities().
   */
  private function normalizeDocument(FileInterface $file, array $document, string $documentId, array $accountSeverities): array {
    $publishable = $document['publishable'] ?? NULL;
    $strict = is_bool($publishable);
    $verdict = $strict ? $publishable : ($document['compliant'] ?? NULL);
    $recognizedSignal = is_bool($verdict);
    $passed = $verdict === TRUE;

    $blocking = [];
    $nonBlocking = [];
    foreach ((array) ($document['issues'] ?? []) as $issue) {
      // Rules turned off in the portal are still listed but never count.
      if (!is_array($issue) || empty($issue['counted'])) {
        continue;
      }

      $severity = $accountSeverities[(string) ($issue['id'] ?? '')] ?? '';
      if ($strict && $severity === 'warning') {
        $nonBlocking[] = $this->formatIssue($issue, $severity);
      }
      else {
        $blocking[] = $this->formatIssue($issue, $severity);
      }
    }
    $errors = array_merge($blocking, $nonBlocking);

    if (!$recognizedSignal) {
      $errors[] = 'Planetaria response format was not recognized.';
    }
    elseif (!$passed && $errors === []) {
      $errors[] = 'Planetaria reported accessibility issues.';
    }

    $ruleLine = "Rule: WCAG 2.2 compliance, per the account's Planetaria validation settings.";

    if ($passed) {
      $summaryText = $errors !== []
        ? sprintf(
          "PDF passed validation.\n\nSome accessibility issues are not blocking but should be corrected when possible.\n- Non-blocking issues: %d\n\n%s",
          count($errors),
          $ruleLine
        )
        : 'PDF passed validation.';
    }
    else {
      $blockerLines = [];
      foreach ((array) ($document['blockers'] ?? []) as $blocker) {
        if (is_array($blocker) && !empty($blocker['label'])) {
          $blockerLines[] = '- ' . $blocker['label'];
        }
      }
      if ($blockerLines === []) {
        $blockerLines[] = '- Blocking issues: ' . count($blocking);
      }

      $summaryText = sprintf(
        "PDF did not pass validation.\n\nPlease fix the blocking accessibility issues and re-upload.\n%s\n\n%s",
        implode("\n", $blockerLines),
        $ruleLine
      );
    }

    $this->markSummary($file, $passed ? [] : $errors, $summaryText, $documentId);

    return [
      'ok' => TRUE,
      'passed' => $passed,
      'summary' => $summaryText,
      'errors' => $errors,
      'raw' => $document,
      'report_id' => $documentId,
      'report_url' => $this->buildReportUrl($documentId),
    ];
  }

  /**
   * Write a readable summary to the file entity.
   */
  private function markSummary(FileInterface $file, array $errors = [], string $summary = '', string $reportId = ''): void {
    if (!$file->hasField('field_pdf_audit_summary')) {
      return;
    }

    try {
      $text = $summary ?: 'Planetaria validation failed.';

      // DetailsModalController extracts the first URL in this text to build
      // its own "View full report" link, then strips a line that reads
      // exactly "View full report:" \u2014 the wording here must match that
      // literally or the link building/cleanup both silently no-op.
      if ($reportId !== '') {
        $text .= "\n\nView full report: " . $this->buildReportUrl($reportId);
      }

      if (!empty($errors)) {
        $text .= "\n\nIssues:\n- " . implode("\n- ", $errors);
      }

      $maxLength = 20000;
      if (strlen($text) > $maxLength) {
        $text = substr($text, 0, $maxLength) . "\n\n[truncated]";
      }

      $file->set('field_pdf_audit_summary', $text);

      // A still-temporary, not-yet-attached file (e.g. the user clicked
      // "Start the PDF compliance check" before saving the media entity)
      // can't be saved directly here without racing the save that attaches
      // it later in the same request; defer via the same tempstore +
      // hook_entity_presave() pattern used for field_pdf_audit_status.
      if (_jcc_pdf_upload_validation_checker_can_save_file_now($file)) {
        $file->save();
      }
      else {
        _jcc_pdf_upload_validation_checker_store_pending_audit_summary_update((int) $file->id(), $text);
      }
    }
    catch (\Throwable $e) {
      \Drupal::logger('jcc_pdf_upload_validation_checker')->error(
        'Unable to write audit summary for file @fid: @message',
        [
          '@fid' => $file->id(),
          '@message' => $e->getMessage(),
        ]
      );
    }
  }

}
