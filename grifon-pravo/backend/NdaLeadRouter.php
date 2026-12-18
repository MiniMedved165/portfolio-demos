<?php
/**
 * ГРИФОН · ПРАВО — Маршрутизатор конфиденциальных обращений под NDA (PHP 8.3).
 *
 * Обеспечивает:
 * - строгую валидацию обязательного согласия субъекта ПДн по 152-ФЗ РФ;
 * - ACL-маршрутизацию по 4 практикам бюро (Корпоративное право, Налоги и споры,
 *   Недвижимость и активы, Защита частного капитала) с изоляцией видимости;
 * - генерацию уникального реестрового номера обращения формата GRF-XXXX;
 * - криптографическое хеширование IP/User-Agent для журнала аудита безопасности;
 * - постановку SLA-задачи дежурному старшему партнёру.
 */

declare(strict_types=1);

namespace GrifonPravo\EspoCrm;

use InvalidArgumentException;
use RuntimeException;

final class NdaLeadRouter
{
    /**
     * Матрица ACL-команд и ответственных партнёров по практикам бюро.
     *
     * @var array<string, array{
     *   teamId: string,
     *   partnerUserId: string,
     *   label: string,
     *   slaMinutes: int,
     *   defaultPriority: string
     * }>
     */
    private const array PRACTICE_ACL_MATRIX = [
        'corporate' => [
            'teamId'          => '65a10001corp00001',
            'partnerUserId'   => '65a10001usr000101',
            'label'           => 'Корпоративное право',
            'slaMinutes'      => 60,
            'defaultPriority' => 'High',
        ],
        'tax' => [
            'teamId'          => '65a10001tax000002',
            'partnerUserId'   => '65a10001usr000102',
            'label'           => 'Налоги и споры',
            'slaMinutes'      => 45,
            'defaultPriority' => 'Urgent',
        ],
        'estate' => [
            'teamId'          => '65a10001est000003',
            'partnerUserId'   => '65a10001usr000103',
            'label'           => 'Недвижимость и активы',
            'slaMinutes'      => 90,
            'defaultPriority' => 'High',
        ],
        'capital' => [
            'teamId'          => '65a10001cap000004',
            'partnerUserId'   => '65a10001usr000104',
            'label'           => 'Защита частного капитала',
            'slaMinutes'      => 30,
            'defaultPriority' => 'Urgent',
        ],
    ];

    /**
     * Допустимые типы юридических задач.
     *
     * @var array<string, string>
     */
    private const array TASK_TYPES = [
        'audit'       => 'Правовой аудит и оценка рисков',
        'dispute'     => 'Судебный или налоговый спор',
        'transaction' => 'Сопровождение сделки / M&A',
        'protection'  => 'Защита активов и структурирование',
        'retainer'    => 'Абонентское сопровождение бизнеса',
    ];

    public function __construct(
        private readonly EspoCrmSelfHostedClient $client,
        private readonly string $auditSalt,
        private readonly string $auditLogPath = '/var/log/grifon/consent_152fz.ndjson',
    ) {
    }

    /**
     * Приём, валидация и ACL-маршрутизация обращения доверителя.
     *
     * @param array<string, mixed> $input
     * @return array{
     *   ok: bool,
     *   case_number: string,
     *   espo_lead_id: string,
     *   practice_label: string,
     *   acl_team_id: string,
     *   security_mode: string,
     *   sla_minutes: int,
     *   consent_152fz_id: string
     * }
     */
    public function route(array $input, string $clientIp, string $userAgent): array
    {
        $consentAccepted = filter_var($input['consent_152fz'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if (!$consentAccepted) {
            throw new InvalidArgumentException('Требуется подтверждение согласия на обработку персональных данных (152-ФЗ РФ).');
        }

        $name    = $this->sanitizeText((string) ($input['name'] ?? ''), 80);
        $company = $this->sanitizeText((string) ($input['company'] ?? ''), 120);
        $phone   = $this->normalizeRussianPhone((string) ($input['phone'] ?? ''));
        $summary = $this->sanitizeText((string) ($input['summary'] ?? ''), 2000);

        if ($name === '') {
            throw new InvalidArgumentException('Укажите имя доверителя или представителя.');
        }
        if ($phone === '') {
            throw new InvalidArgumentException('Укажите корректный контактный телефон.');
        }

        $practiceKey = strtolower(trim((string) ($input['practice'] ?? 'corporate')));
        $acl         = self::PRACTICE_ACL_MATRIX[$practiceKey] ?? self::PRACTICE_ACL_MATRIX['corporate'];

        $taskKey   = strtolower(trim((string) ($input['task_type'] ?? 'audit')));
        $taskLabel = self::TASK_TYPES[$taskKey] ?? self::TASK_TYPES['audit'];

        $ndaRequested   = filter_var($input['nda'] ?? true, FILTER_VALIDATE_BOOLEAN);
        $securityMode   = $ndaRequested ? 'NDA-Restricted' : 'Standard-RF-152FZ';
        $caseNumber     = $this->generateCaseNumber();
        $consentAuditId = $this->generateConsentAuditId($phone, $clientIp);
        $timestampUtc   = gmdate('Y-m-d\TH:i:s\Z');
        $ipHash         = hash('sha256', $clientIp . '|' . $this->auditSalt);
        $uaHash         = hash('sha256', $userAgent . '|' . $this->auditSalt);

        // Формируем строго изолированную карточку Lead для профильной ACL-команды
        $leadPayload = [
            'firstName'         => $name,
            'lastName'          => $company !== '' ? $company : 'Частный доверитель',
            'phoneNumber'       => $phone,
            'status'            => 'New',
            'source'            => 'Web Contour (RU-152FZ)',
            'assignedUserId'    => $acl['partnerUserId'],
            'teamsIds'          => [$acl['teamId']],
            'description'       => sprintf(
                "[%s] Задача: %s\nПрактика: %s\nРежим: %s\nКомментарий: %s",
                $caseNumber,
                $taskLabel,
                $acl['label'],
                $securityMode,
                $summary !== '' ? $summary : 'Не указан'
            ),
            'cCaseNumber'       => $caseNumber,
            'cPracticeArea'     => $acl['label'],
            'cTaskType'         => $taskLabel,
            'cSecurityLevel'    => $securityMode,
            'cConsent152Fz'     => true,
            'cConsentAuditId'   => $consentAuditId,
            'cConsentTimestamp' => gmdate('Y-m-d H:i:s'),
            'cClientIpHash'     => $ipHash,
            'cClientUaHash'     => $uaHash,
        ];

        $existing = $this->client->findRecentLeadByPhone($phone);
        $lead     = $this->client->createLead($leadPayload);
        $leadId   = (string) ($lead['id'] ?? '');

        if ($leadId === '') {
            throw new RuntimeException('Локальный реестр EspoCRM не вернул идентификатор созданного обращения.');
        }

        // Неизменяемая запись в журнале аудита EspoCRM
        $auditText = sprintf(
            'Обращение %s зарегистрировано в локальном контуре РФ (152-ФЗ). ' .
            'Согласие ПДн ID: %s (%s). ACL-команда: %s. Режим конфиденциальности: %s.%s',
            $caseNumber,
            $consentAuditId,
            $timestampUtc,
            $acl['label'],
            $securityMode,
            $existing !== null ? ' Обнаружено предыдущее обращение доверителя: ' . (string) ($existing['id'] ?? '') . '.' : ''
        );

        $this->client->appendAuditNote('Lead', $leadId, $auditText, [$acl['teamId']]);

        // SLA-задача дежурному старшему партнёру практики
        $this->client->createPartnerTask(
            leadId: $leadId,
            title: sprintf('[%s] %s — %s (%s)', $caseNumber, $acl['label'], $name, $securityMode),
            description: sprintf("Задача: %s.\n%s", $taskLabel, $ndaRequested ? 'Подготовить и направить NDA до первичного созвона.' : 'Связаться с доверителем в рамках SLA.'),
            priority: $acl['defaultPriority'],
            teamIds: [$acl['teamId']],
            assignedUserId: $acl['partnerUserId'],
            slaMinutes: $acl['slaMinutes'],
        );

        // Локальный неизменяемый аудит-лог согласий 152-ФЗ (append-only NDJSON)
        $this->writeLocalConsentAudit([
            'timestamp_utc'    => $timestampUtc,
            'consent_audit_id' => $consentAuditId,
            'case_number'      => $caseNumber,
            'espo_lead_id'     => $leadId,
            'practice_key'     => $practiceKey,
            'acl_team_id'      => $acl['teamId'],
            'nda_requested'    => $ndaRequested,
            'ip_hash'          => $ipHash,
            'ua_hash'          => $uaHash,
            'law_basis'        => '152-FZ-RF-Art9',
        ]);

        return [
            'ok'               => true,
            'case_number'      => $caseNumber,
            'espo_lead_id'     => $leadId,
            'practice_label'   => $acl['label'],
            'acl_team_id'      => $acl['teamId'],
            'security_mode'    => $securityMode,
            'sla_minutes'      => $acl['slaMinutes'],
            'consent_152fz_id' => $consentAuditId,
        ];
    }

    private function generateCaseNumber(): string
    {
        return sprintf('GRF-%04d', random_int(1000, 9999));
    }

    private function generateConsentAuditId(string $phone, string $clientIp): string
    {
        $entropy = bin2hex(random_bytes(4));
        $digest  = substr(hash('sha256', $phone . '|' . $clientIp . '|' . $entropy . '|' . $this->auditSalt), 0, 10);

        return 'FZ152-' . strtoupper($digest);
    }

    private function normalizeRussianPhone(string $raw): string
    {
        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        if (strlen($digits) === 11 && str_starts_with($digits, '8')) {
            $digits = '7' . substr($digits, 1);
        } elseif (strlen($digits) === 10 && str_starts_with($digits, '9')) {
            $digits = '7' . $digits;
        }

        if (strlen($digits) < 10 || strlen($digits) > 15) {
            return '';
        }

        return '+' . $digits;
    }

    private function sanitizeText(string $value, int $maxLength): string
    {
        $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', trim($value)) ?? '';
        return mb_substr($clean, 0, $maxLength);
    }

    /**
     * @param array<string, mixed> $record
     */
    private function writeLocalConsentAudit(array $record): void
    {
        $dir = dirname($this->auditLogPath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        $line = json_encode($record, JSON_UNESCAPED_UNICODE) . PHP_EOL;
        @file_put_contents($this->auditLogPath, $line, FILE_APPEND | LOCK_EX);
    }
}
