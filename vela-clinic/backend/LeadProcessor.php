<?php

declare(strict_types=1);

namespace VelaClinic\AmoCrm;

use InvalidArgumentException;

/**
 * Процессор онлайн-записей VELA CLINIC:
 * 1. Нормализация российского телефона в E.164 (+7XXXXXXXXXX) и валидация заявки.
 * 2. Антидубль контакта пациента в AmoCRM с проверкой совпадения цифр телефона.
 * 3. Создание сделки в воронке клиники с UTM-тегами, выбранным врачом, услугой и слотом.
 * 4. Автоматическая постановка задачи координатору «Перезвонить за 15 минут».
 */
final class LeadProcessor
{
    public const int DEFAULT_PIPELINE_ID = 7814200;
    public const int DEFAULT_STATUS_ID   = 64321100;
    public const int CALLBACK_SLA_SEC    = 900; // 15 минут

    /** Справочник направлений клиники и ориентировочных цен (в рублях). */
    private const array SERVICE_CATALOG = [
        'estetica' => [
            'title'     => 'Эстетическая стоматология (Виниры E-max / Отбеливание)',
            'direction' => 'Эстетика',
            'price'     => 185000,
        ],
        'implant' => [
            'title'     => 'Имплантация Straumann / 3D-навигация',
            'direction' => 'Имплантология',
            'price'     => 95000,
        ],
        'ortho' => [
            'title'     => 'Ортодонтия и прозрачные элайнеры',
            'direction' => 'Ортодонтия',
            'price'     => 220000,
        ],
        'hygiene' => [
            'title'     => 'Профессиональная гигиена и диагностика КТ',
            'direction' => 'Профилактика',
            'price'     => 12500,
        ],
    ];

    /**
     * @param array{
     *     pipeline_id?: int,
     *     status_id?: int,
     *     responsible_user_id?: int,
     *     field_doctor_id?: int,
     *     field_slot_id?: int,
     *     field_utm_campaign_id?: int
     * } $options
     */
    public function __construct(
        private readonly AmoCrmClient $client,
        private readonly array $options = [],
    ) {
    }

    /**
     * Нормализация российского номера телефона в строгий формат +79991234567.
     */
    public static function normalizePhone(string $raw): string
    {
        $digits = preg_replace('/\D+/', '', $raw) ?? '';

        if (strlen($digits) === 11 && $digits[0] === '8') {
            $digits = '7' . substr($digits, 1);
        } elseif (strlen($digits) === 10 && $digits[0] === '9') {
            $digits = '7' . $digits;
        }

        if (strlen($digits) < 11 || strlen($digits) > 15) {
            throw new InvalidArgumentException('Некорректный формат номера телефона.');
        }

        return '+' . $digits;
    }

    /**
     * Обработать новую онлайн-запись с сайта VELA CLINIC.
     *
     * @param array<string, mixed> $payload
     * @return array{
     *     ok: bool,
     *     visit_code: string,
     *     lead_id: int,
     *     contact_id: int,
     *     deduplicated: bool,
     *     normalized_phone: string,
     *     callback_deadline_iso: string,
     *     task_id: int
     * }
     */
    public function processAppointment(array $payload): array
    {
        $name  = $this->sanitizeText((string) ($payload['name'] ?? ''), 120);
        $phone = self::normalizePhone((string) ($payload['phone'] ?? ''));

        if ($name === '') {
            $name = 'Пациент с сайта VELA CLINIC';
        }

        $serviceCode = strtolower(trim((string) ($payload['service_code'] ?? '')));
        $catalogItem = self::SERVICE_CATALOG[$serviceCode] ?? null;

        $serviceTitle = $this->sanitizeText(
            (string) ($payload['service'] ?? ($catalogItem['title'] ?? 'Первичная консультация')),
            160
        );
        $direction = $this->sanitizeText(
            (string) ($payload['direction'] ?? ($catalogItem['direction'] ?? 'Общая консультация')),
            60
        );
        $doctor = $this->sanitizeText((string) ($payload['doctor'] ?? 'Дежурный координатор'), 100);
        $date   = $this->sanitizeText((string) ($payload['date'] ?? 'Ближайший свободный день'), 40);
        $slot   = $this->sanitizeText((string) ($payload['slot'] ?? 'По согласованию'), 40);
        $budget = max(0, (int) ($payload['estimated_price'] ?? ($catalogItem['price'] ?? 0)));

        $utmSource   = $this->sanitizeText((string) ($payload['utm_source'] ?? ''), 40);
        $utmCampaign = $this->sanitizeText((string) ($payload['utm_campaign'] ?? 'direct'), 80);

        // 1. Антидубль контакта по нормализованному номеру телефона
        $existingContactId = $this->findExactContactByPhone($phone);
        $deduplicated = $existingContactId !== null;

        if ($existingContactId === null) {
            $created = $this->client->createContact([
                'name'                 => $name,
                'custom_fields_values' => [
                    [
                        'field_code' => 'PHONE',
                        'values'     => [['value' => $phone, 'enum_code' => 'MOB']],
                    ],
                ],
            ]);
            $contactId = (int) $created['id'];
        } else {
            $contactId = $existingContactId;
        }

        // 2. Сбор тегов и пользовательских полей сделки
        $tags = [
            ['name' => 'vela-clinic.ru'],
            ['name' => $direction],
        ];
        if ($utmSource !== '') {
            $tags[] = ['name' => 'utm:' . $utmSource];
        }

        $pipelineId        = (int) ($this->options['pipeline_id'] ?? self::DEFAULT_PIPELINE_ID);
        $statusId          = (int) ($this->options['status_id'] ?? self::DEFAULT_STATUS_ID);
        $responsibleUserId = (int) ($this->options['responsible_user_id'] ?? 0);

        $visitCode = sprintf('VL-%04d', random_int(1000, 9999));

        $leadPayload = [
            'name'        => sprintf('[%s] %s — %s', $visitCode, $serviceTitle, $name),
            'price'       => $budget,
            'pipeline_id' => $pipelineId,
            'status_id'   => $statusId,
            '_embedded'   => [
                'contacts' => [['id' => $contactId]],
                'tags'     => $tags,
            ],
            'custom_fields_values' => [
                [
                    'field_id' => (int) ($this->options['field_doctor_id'] ?? 904112),
                    'values'   => [['value' => $doctor]],
                ],
                [
                    'field_id' => (int) ($this->options['field_slot_id'] ?? 904114),
                    'values'   => [['value' => trim("{$date} {$slot}")]],
                ],
                [
                    'field_id' => (int) ($this->options['field_utm_campaign_id'] ?? 904115),
                    'values'   => [['value' => $utmCampaign]],
                ],
            ],
        ];

        if ($responsibleUserId > 0) {
            $leadPayload['responsible_user_id'] = $responsibleUserId;
        }

        $lead   = $this->client->createLead($leadPayload);
        $leadId = (int) $lead['id'];

        // 3. Детальное примечание в карточку сделки
        $comment = trim((string) ($payload['comment'] ?? ''));
        $noteLines = [
            "Онлайн-запись с сайта VELA CLINIC ({$visitCode})",
            "Пациент: {$name} ({$phone})",
            "Направление: {$direction} — {$serviceTitle}",
            "Врач: {$doctor}",
            "Желаемое время: {$date}, {$slot}",
        ];
        if ($comment !== '') {
            $noteLines[] = 'Комментарий пациента: ' . $this->sanitizeText($comment, 400);
        }
        $this->client->addLeadNote($leadId, implode("\n", $noteLines));

        // 4. Автозадача координатору клиники: перезвонить в течение 15 минут
        $deadlineTs = time() + self::CALLBACK_SLA_SEC;
        $taskData = [
            'entity_id'     => $leadId,
            'entity_type'   => 'leads',
            'task_type_id'  => 1, // Связаться с клиентом
            'complete_till' => $deadlineTs,
            'text'          => sprintf(
                'Перезвонить пациенту %s (%s) за 15 мин. Номер визита: %s. Услуга: %s. Врач: %s (%s, %s).',
                $name,
                $phone,
                $visitCode,
                $serviceTitle,
                $doctor,
                $date,
                $slot
            ),
        ];
        if ($responsibleUserId > 0) {
            $taskData['responsible_user_id'] = $responsibleUserId;
        }

        $task   = $this->client->createTask($taskData);
        $taskId = (int) ($task['id'] ?? 0);

        return [
            'ok'                    => $leadId > 0,
            'visit_code'            => $visitCode,
            'lead_id'               => $leadId,
            'contact_id'            => $contactId,
            'deduplicated'          => $deduplicated,
            'normalized_phone'      => $phone,
            'callback_deadline_iso' => gmdate('c', $deadlineTs),
            'task_id'               => $taskId,
        ];
    }

    /**
     * Точный поиск существующего контакта по последним 10 цифрам номера телефона.
     */
    private function findExactContactByPhone(string $normalizedPhone): ?int
    {
        $targetTail = substr(preg_replace('/\D+/', '', $normalizedPhone) ?? '', -10);
        if (strlen($targetTail) < 10) {
            return null;
        }

        $candidates = $this->client->searchContacts($targetTail, 15);
        foreach ($candidates as $contact) {
            $fields = $contact['custom_fields_values'] ?? [];
            if (!is_array($fields)) {
                continue;
            }
            foreach ($fields as $field) {
                if (($field['field_code'] ?? '') !== 'PHONE') {
                    continue;
                }
                foreach ($field['values'] ?? [] as $val) {
                    $digits = preg_replace('/\D+/', '', (string) ($val['value'] ?? '')) ?? '';
                    if (strlen($digits) >= 10 && substr($digits, -10) === $targetTail) {
                        return (int) $contact['id'];
                    }
                }
            }
        }

        return null;
    }

    private function sanitizeText(string $value, int $maxLength): string
    {
        $clean = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value));
        $clean = (string) preg_replace('/\s+/u', ' ', $clean);
        return mb_substr($clean, 0, $maxLength, 'UTF-8');
    }
}
