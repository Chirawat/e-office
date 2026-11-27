<?php

declare(strict_types=1);

namespace common\components;

use common\models\Document;
use common\models\DocumentAssignment;
use common\models\LineNotificationQueue;
use common\models\Memo;
use common\models\SystemSetting;
use common\models\User;
use Yii;
use yii\helpers\Url;

class LineMessagingService
{
    private string $apiBase = 'https://api.line.me/v2/bot';

    /**
     * แจ้งเตือนเมื่อครูหรือบุคลากรได้รับมอบหมายหนังสือเข้าใหม่ (Flex Message พร้อมปุ่มเปิดอ่าน)
     * รองรับโหมดประหยัดโควตา (Digest + Cooldown) ตามการตั้งค่าระบบ
     */
    public function notifyAssignedDocument(User $recipient, Document $document, User $actor, string $instruction = ''): bool
    {
        if (!SystemSetting::isLineNotifyEnabled()) {
            return false;
        }
        if ($recipient->line_user_id === null || $recipient->line_user_id === '') {
            Yii::warning('LINE notification skipped: recipient has no line_user_id. user_id=' . $recipient->id, __METHOD__);
            return false;
        }

        $isUrgent = in_array($document->urgency, [Document::URGENCY_VERY_URGENT, Document::URGENCY_MOST_URGENT], true);
        if ($this->shouldQueueForDigest($recipient, $isUrgent, 'ได้รับมอบหมายงานใหม่')) {
            return $this->enqueueNotification(
                $recipient,
                LineNotificationQueue::EVENT_DOCUMENT_ASSIGNED,
                LineNotificationQueue::REF_DOCUMENT,
                (int) $document->id,
                'ได้รับมอบหมายงานใหม่',
                $document->subject,
                'เลขรับ ' . $document->receive_no . ($instruction !== '' ? ' · ' . $instruction : ''),
                $isUrgent
            );
        }

        if ($this->shouldSkipRealtimeByCooldown($recipient, $isUrgent)) {
            $this->logSkippedByCooldown(
                $recipient,
                LineNotificationQueue::EVENT_DOCUMENT_ASSIGNED,
                LineNotificationQueue::REF_DOCUMENT,
                (int) $document->id,
                'ได้รับมอบหมายงานใหม่',
                $document->subject,
                $isUrgent
            );
            return true;
        }

        $altText = 'คุณได้รับมอบหมายงานใหม่: ' . $document->subject;
        $flex = $this->buildAssignedDocumentFlex($document, $actor, $instruction);

        $sent = $this->pushFlex($recipient->line_user_id, $altText, $flex);
        if (!$sent) {
            Yii::warning('pushFlex failed for assigned document, falling back to text. user_id=' . $recipient->id, __METHOD__);
            $lines = [
                'คุณได้รับมอบหมายงานใหม่',
                '',
                'เลขรับ: ' . $document->receive_no,
                'เรื่อง: ' . $document->subject,
                'จาก: ' . $document->sender,
                'ผู้มอบหมาย: ' . $actor->displayName(),
            ];
            if ($instruction !== '') {
                $lines[] = 'หมายเหตุ: ' . $instruction;
            }
            $lines[] = '';
            $lines[] = 'เปิดงาน: ' . Url::to(['/document/view', 'id' => $document->id], true);
            $sent = $this->pushText($recipient->line_user_id, implode("\n", $lines));
        }

        if ($sent) {
            $this->logImmediateSent(
                $recipient,
                LineNotificationQueue::EVENT_DOCUMENT_ASSIGNED,
                LineNotificationQueue::REF_DOCUMENT,
                (int) $document->id,
                'ได้รับมอบหมายงานใหม่',
                $document->subject,
                $isUrgent
            );
        }

        return $sent;
    }

    /**
     * แจ้งเตือนกระบวนการหนังสือรับ (เสนอผู้ตรวจสอบ/อนุมัติ, เสนอรอง ผอ., เสนอ ผอ., ส่งกลับแก้ไข)
     * รองรับโหมดประหยัดโควตา (Digest + Cooldown) ตามการตั้งค่าระบบ
     */
    public function notifyDocumentWorkflow(User $recipient, Document $document, User $actor, string $title, string $message = ''): bool
    {
        if (!SystemSetting::isLineNotifyEnabled()) {
            return false;
        }
        if ($recipient->line_user_id === null || $recipient->line_user_id === '') {
            return false;
        }

        $isUrgent = in_array($document->urgency, [Document::URGENCY_VERY_URGENT, Document::URGENCY_MOST_URGENT], true);
        if ($this->shouldQueueForDigest($recipient, $isUrgent, $title)) {
            return $this->enqueueNotification(
                $recipient,
                LineNotificationQueue::EVENT_DOCUMENT_WORKFLOW,
                LineNotificationQueue::REF_DOCUMENT,
                (int) $document->id,
                $title,
                $document->subject,
                'เลขรับ ' . $document->receive_no . ($message !== '' ? ' · ' . $message : ''),
                $isUrgent
            );
        }

        if ($this->shouldSkipRealtimeByCooldown($recipient, $isUrgent)) {
            $this->logSkippedByCooldown(
                $recipient,
                LineNotificationQueue::EVENT_DOCUMENT_WORKFLOW,
                LineNotificationQueue::REF_DOCUMENT,
                (int) $document->id,
                $title,
                $document->subject,
                $isUrgent
            );
            return true;
        }

        $altText = $title . ': ' . $document->subject;
        $flex = $this->buildDocumentWorkflowFlex($recipient, $document, $actor, $title, $message);

        $sent = $this->pushFlex($recipient->line_user_id, $altText, $flex);
        if (!$sent) {
            Yii::warning('pushFlex failed for document workflow, falling back to text. user_id=' . $recipient->id, __METHOD__);
            $lines = [
                $title,
                '',
                'เลขรับ: ' . $document->receive_no,
                'เรื่อง: ' . $document->subject,
                'จาก: ' . $document->sender,
                'ดำเนินการโดย: ' . $actor->displayName(),
            ];
            if ($message !== '') {
                $lines[] = 'ข้อความ: ' . $message;
            }
            $lines[] = '';
            $lines[] = 'เปิดดูเอกสาร: ' . Url::to(['/document/view', 'id' => $document->id], true);
            $sent = $this->pushText($recipient->line_user_id, implode("\n", $lines));
        }
        if ($sent) {
            $this->logImmediateSent(
                $recipient,
                LineNotificationQueue::EVENT_DOCUMENT_WORKFLOW,
                LineNotificationQueue::REF_DOCUMENT,
                (int) $document->id,
                $title,
                $document->subject,
                $isUrgent
            );
        }

        return $sent;
    }

    /**
     * แจ้งเตือนเกี่ยวกับบันทึกข้อความ e-Memo (Flex Message พร้อมปุ่มเปิดดู)
     * รองรับโหมดประหยัดโควตา (Digest + Cooldown) ตามการตั้งค่าระบบ
     */
    public function notifyMemo(User $recipient, Memo $memo, User $actor, string $message): bool
    {
        if (!SystemSetting::isLineNotifyEnabled()) {
            return false;
        }
        if ($recipient->line_user_id === null || $recipient->line_user_id === '') {
            Yii::warning('LINE notification skipped: recipient has no line_user_id. user_id=' . $recipient->id, __METHOD__);
            return false;
        }

        if ($this->shouldQueueForDigest($recipient, false, $message)) {
            return $this->enqueueNotification(
                $recipient,
                LineNotificationQueue::EVENT_MEMO,
                LineNotificationQueue::REF_MEMO,
                (int) $memo->id,
                $message,
                $memo->subject,
                'บันทึกเสนอ ' . ($memo->memo_no ?: 'ยังไม่ระบุเลขที่'),
                false
            );
        }

        if ($this->shouldSkipRealtimeByCooldown($recipient, false)) {
            $this->logSkippedByCooldown(
                $recipient,
                LineNotificationQueue::EVENT_MEMO,
                LineNotificationQueue::REF_MEMO,
                (int) $memo->id,
                $message,
                $memo->subject,
                false
            );
            return true;
        }

        $altText = $message . ': ' . $memo->subject;
        $flex = $this->buildMemoFlex($memo, $actor, $message);

        $sent = $this->pushFlex($recipient->line_user_id, $altText, $flex);
        if (!$sent) {
            Yii::warning('pushFlex failed for memo, falling back to text. user_id=' . $recipient->id, __METHOD__);
            $lines = [
                $message,
                '',
                'บันทึกเสนอ: ' . ($memo->memo_no ?: 'ยังไม่ระบุเลขที่'),
                'เรื่อง: ' . $memo->subject,
                'ผู้ดำเนินการ: ' . $actor->displayName(),
                '',
                'เปิดบันทึก: ' . Url::to(['/memo/view', 'id' => $memo->id], true),
            ];
            $sent = $this->pushText($recipient->line_user_id, implode("\n", $lines));
        }

        if ($sent) {
            $this->logImmediateSent(
                $recipient,
                LineNotificationQueue::EVENT_MEMO,
                LineNotificationQueue::REF_MEMO,
                (int) $memo->id,
                $message,
                $memo->subject,
                false
            );
        }

        return $sent;
    }

    /**
     * ส่งข้อความสรุปรวม (Digest) จากคิวทั้งหมด โดยเช็ค Cooldown และตัดรายการที่รับทราบ/ปิดเรื่องแล้วออกอัตโนมัติ
     *
     * @return array{sent_users: int, sent_items: int, skipped_items: int, deferred_users: int}
     */
    public function flushDigestQueue(bool $ignoreCooldown = false): array
    {
        $result = [
            'sent_users' => 0,
            'sent_items' => 0,
            'skipped_items' => 0,
            'deferred_users' => 0,
        ];

        if (!SystemSetting::isLineNotifyEnabled()) {
            return $result;
        }

        try {
            $pendingItems = LineNotificationQueue::find()
                ->with(['user'])
                ->where(['status' => LineNotificationQueue::STATUS_PENDING])
                ->orderBy(['created_at' => SORT_ASC, 'id' => SORT_ASC])
                ->all();
        } catch (\Throwable $e) {
            Yii::warning('flushDigestQueue failed to query queue: ' . $e->getMessage(), __METHOD__);
            return $result;
        }

        if ($pendingItems === []) {
            return $result;
        }

        $byUser = [];
        foreach ($pendingItems as $item) {
            $byUser[(int) $item->user_id][] = $item;
        }

        $now = time();
        $cooldownSeconds = SystemSetting::getLineCooldownMinutes() * 60;

        foreach ($byUser as $userId => $items) {
            $recipient = $items[0]->user;
            if (!$recipient instanceof User || $recipient->status !== User::STATUS_ACTIVE || empty($recipient->line_user_id)) {
                foreach ($items as $item) {
                    $item->status = LineNotificationQueue::STATUS_SKIPPED;
                    $item->sent_at = $now;
                    $item->save(false, ['status', 'sent_at']);
                    $result['skipped_items']++;
                }
                continue;
            }

            // Smart Skip: ตัดรายการที่ถูกดำเนินการ/รับทราบ/ปิดเรื่องไปแล้วออกก่อนส่ง
            $activeItems = [];
            $seenRefs = [];
            foreach ($items as $item) {
                $refKey = $item->ref_type . ':' . $item->ref_id;
                if (isset($seenRefs[$refKey]) || $this->isQueuedItemAlreadyResolved($item, $recipient)) {
                    $item->status = LineNotificationQueue::STATUS_SKIPPED;
                    $item->sent_at = $now;
                    $item->save(false, ['status', 'sent_at']);
                    $result['skipped_items']++;
                    continue;
                }
                $seenRefs[$refKey] = true;
                $activeItems[] = $item;
            }

            if ($activeItems === []) {
                continue;
            }

            // ตรวจสอบ Cooldown (ไม่ยิงซ้ำให้บุคคลเดิมภายในระยะเวลา Cooldown)
            if (!$ignoreCooldown && $cooldownSeconds > 0) {
                $lastSentAt = LineNotificationQueue::lastSentAtForUser($userId);
                if ($lastSentAt !== null && ($now - $lastSentAt) < $cooldownSeconds) {
                    $result['deferred_users']++;
                    continue;
                }
            }

            // รวมรายการทั้งหมดของคนนี้ส่งเป็น 1 Flex Card สรุป (ใช้โควตาแค่ 1 ข้อความ!)
            $count = count($activeItems);
            $workbenchUrl = $this->normalizeHttpsUrl($this->buildAbsoluteWorkbenchUrl());
            $altText = "📋 สรุปงาน e-Office รอดำเนินการ ({$count} เรื่อง)";
            $flex = $this->buildDigestFlex($recipient, $activeItems, $workbenchUrl);

            $sent = $this->pushFlex($recipient->line_user_id, $altText, $flex);
            if (!$sent) {
                Yii::warning('pushFlex failed for digest queue, falling back to text. user_id=' . $recipient->id, __METHOD__);
                $lines = [
                    "📋 สรุปงาน e-Office รอดำเนินการ ({$count} เรื่อง)",
                    '',
                ];
                $maxPreview = 5;
                foreach (array_slice($activeItems, 0, $maxPreview) as $idx => $it) {
                    $num = $idx + 1;
                    $subj = mb_strimwidth($it->subject, 0, 80, '...', 'UTF-8');
                    $lines[] = "{$num}. {$subj}";
                    $lines[] = "   • {$it->title}";
                }
                if ($count > $maxPreview) {
                    $more = $count - $maxPreview;
                    $lines[] = "...และอีก {$more} เรื่อง";
                }
                $lines[] = '';
                $lines[] = 'เปิดโต๊ะทำงานของฉัน: ' . $workbenchUrl;
                $sent = $this->pushText($recipient->line_user_id, implode("\n", $lines));
            }
            if ($sent) {
                $batchKey = 'digest_' . $userId . '_' . $now . '_' . random_int(100, 999);
                foreach ($activeItems as $it) {
                    $it->status = LineNotificationQueue::STATUS_SENT;
                    $it->sent_at = $now;
                    $it->batch_key = $batchKey;
                    $it->save(false, ['status', 'sent_at', 'batch_key']);
                }
                $result['sent_users']++;
                $result['sent_items'] += $count;
            }
        }

        return $result;
    }

    /**
     * กำหนดว่าควรเก็บลงคิวรอบ 11:00 / 15:00 น. (Digest) หรือส่งทันที (Real-time)
     * - ส่งทันที: ธุรการ (officer), ผู้ตรวจสอบ/อนุมัติ, รอง ผอ./ผู้ช่วย ผอ. (deputy_director), Admin, และงานด่วนมาก/ด่วนที่สุด
     * - รวมส่งรอบ 11:00 / 15:00 น.: ผอ. (director / รักษาการ ผอ. ในขั้นเสนอ ผอ.), หัวหน้ากลุ่มงาน (staff), และผู้ใช้ทั่วไป/ครู (general_user)
     */
    private function shouldQueueForDigest(User $recipient, bool $isUrgent, string $title = ''): bool
    {
        if (!SystemSetting::isLineQuotaOptimize()) {
            return false;
        }
        if ($isUrgent && SystemSetting::isLineUrgentRealtime()) {
            return false;
        }

        // กรณีเป็น "ผู้รักษาการแทน ผอ." และได้รับงานขั้นเสนอ ผอ. ให้รอรอบ 11:00 / 15:00 น. เหมือน ผอ.
        $isActingDirector = SystemSetting::isActingDirector()
            && (int) $recipient->id === (int) SystemSetting::getActingDirectorUserId();
        if ($isActingDirector && (str_contains($title, 'พิจารณาสั่งการ') || str_contains($title, 'รอ ผอ.'))) {
            return true;
        }

        // กลุ่มทีมกลั่นกรอง (ส่งทันที): ธุรการ, ผู้ตรวจสอบ/อนุมัติ, รอง ผอ./ผู้ช่วย ผอ., Admin
        $approverId = SystemSetting::getDocumentApproverId();
        if ($approverId !== null && (int) $recipient->id === $approverId) {
            return false;
        }
        if (in_array($recipient->role, [User::ROLE_ADMIN, User::ROLE_OFFICER, User::ROLE_DEPUTY_DIRECTOR], true)) {
            return false;
        }

        // กลุ่มรวมส่งรอบ 11:00 / 15:00 น.: ผอ., หัวหน้ากลุ่มงาน, ผู้ใช้ทั่วไป/ครู
        return true;
    }

    /**
     * Short Cooldown สำหรับกลุ่มส่งทันที (กันยิงรัวเวลาลงรับหลายฉบับติดกัน)
     * ยกเว้นหนังสือด่วนมาก/ด่วนที่สุด จะไม่ติด Cooldown
     */
    private function shouldSkipRealtimeByCooldown(User $recipient, bool $isUrgent): bool
    {
        if (!SystemSetting::isLineQuotaOptimize()) {
            return false;
        }
        if ($isUrgent && SystemSetting::isLineUrgentRealtime()) {
            return false;
        }

        $cooldownSeconds = SystemSetting::getLineRealtimeCooldownMinutes() * 60;
        if ($cooldownSeconds <= 0) {
            return false;
        }

        $lastSentAt = LineNotificationQueue::lastSentAtForUser((int) $recipient->id);
        return $lastSentAt !== null && (time() - $lastSentAt) < $cooldownSeconds;
    }

    private function logSkippedByCooldown(
        User $recipient,
        string $eventType,
        string $refType,
        int $refId,
        string $title,
        string $subject,
        bool $isUrgent
    ): void {
        try {
            $now = time();
            (new LineNotificationQueue([
                'user_id' => (int) $recipient->id,
                'event_type' => $eventType,
                'ref_type' => $refType,
                'ref_id' => $refId,
                'title' => mb_substr($title, 0, 255, 'UTF-8'),
                'subject' => mb_substr($subject, 0, 500, 'UTF-8'),
                'detail' => 'skipped_by_realtime_cooldown',
                'is_urgent' => $isUrgent ? 1 : 0,
                'status' => LineNotificationQueue::STATUS_SKIPPED,
                'created_at' => $now,
                'sent_at' => $now,
            ]))->save(false);
        } catch (\Throwable $e) {
            Yii::warning('Failed to log skipped LINE notification: ' . $e->getMessage(), __METHOD__);
        }
    }

    private function enqueueNotification(
        User $recipient,
        string $eventType,
        string $refType,
        int $refId,
        string $title,
        string $subject,
        string $detail,
        bool $isUrgent
    ): bool {
        try {
            $queue = new LineNotificationQueue([
                'user_id' => (int) $recipient->id,
                'event_type' => $eventType,
                'ref_type' => $refType,
                'ref_id' => $refId,
                'title' => mb_substr($title, 0, 255, 'UTF-8'),
                'subject' => mb_substr($subject, 0, 500, 'UTF-8'),
                'detail' => $detail !== '' ? $detail : null,
                'is_urgent' => $isUrgent ? 1 : 0,
                'status' => LineNotificationQueue::STATUS_PENDING,
                'created_at' => time(),
            ]);
            return $queue->save(false);
        } catch (\Throwable $e) {
            Yii::warning('Failed to enqueue LINE notification: ' . $e->getMessage(), __METHOD__);
            return false;
        }
    }

    private function logImmediateSent(
        User $recipient,
        string $eventType,
        string $refType,
        int $refId,
        string $title,
        string $subject,
        bool $isUrgent
    ): void {
        try {
            $now = time();
            (new LineNotificationQueue([
                'user_id' => (int) $recipient->id,
                'event_type' => $eventType,
                'ref_type' => $refType,
                'ref_id' => $refId,
                'title' => mb_substr($title, 0, 255, 'UTF-8'),
                'subject' => mb_substr($subject, 0, 500, 'UTF-8'),
                'is_urgent' => $isUrgent ? 1 : 0,
                'status' => LineNotificationQueue::STATUS_SENT,
                'batch_key' => 'rt_' . $recipient->id . '_' . $now . '_' . random_int(100, 999),
                'created_at' => $now,
                'sent_at' => $now,
            ]))->save(false);
        } catch (\Throwable $e) {
            // Do not fail workflow if queue table isn't migrated yet
            Yii::warning('Failed to log immediate LINE push: ' . $e->getMessage(), __METHOD__);
        }
    }

    private function isQueuedItemAlreadyResolved(LineNotificationQueue $item, User $recipient): bool
    {
        try {
            if ($item->ref_type === LineNotificationQueue::REF_DOCUMENT) {
                $doc = Document::findOne((int) $item->ref_id);
                if ($doc === null || $doc->status === Document::STATUS_COMPLETED) {
                    return true;
                }
                if ($item->event_type === LineNotificationQueue::EVENT_DOCUMENT_ASSIGNED) {
                    $asg = DocumentAssignment::findOne([
                        'document_id' => $doc->id,
                        'assigned_to' => $recipient->id,
                    ]);
                    if ($asg !== null && $asg->isAcknowledged()) {
                        return true;
                    }
                }
            } elseif ($item->ref_type === LineNotificationQueue::REF_MEMO) {
                $memo = Memo::findOne((int) $item->ref_id);
                if ($memo === null || $memo->status === Memo::STATUS_COMPLETED) {
                    return true;
                }
            }
        } catch (\Throwable $e) {
            return false;
        }
        return false;
    }

    private function buildAbsoluteWorkbenchUrl(): string
    {
        if (Yii::$app instanceof \yii\web\Application) {
            return Url::to(['/document/my'], true);
        }
        $base = rtrim((string) (Yii::$app->params['siteBaseUrl'] ?? 'https://eoffice.schoolkc.ac.th'), '/');
        return $base . '/index.php?r=document%2Fmy';
    }

    /**
     * แจ้งเตือนผู้ดูแลระบบเมื่อมีคุณครูสมัครใช้งานใหม่
     */
    public function notifyAdminNewTeacherSignup(User $newTeacher, bool $isAutoApproved = false): void
    {
        if (!SystemSetting::isLineNotifyEnabled()) {
            return;
        }

        $admins = User::find()
            ->where(['role' => User::ROLE_ADMIN, 'status' => User::STATUS_ACTIVE])
            ->andWhere(['is not', 'line_user_id', null])
            ->all();

        $altText = $isAutoApproved
            ? '✨ มีสมาชิกใหม่ (อนุมัติอัตโนมัติแล้ว): ' . $newTeacher->displayName()
            : '🔔 มีคุณครูสมัครใช้งาน e-Office ใหม่: ' . $newTeacher->displayName();
        $flex = $this->buildAdminNewTeacherSignupFlex($newTeacher, $isAutoApproved);

        $deptName = $newTeacher->department?->name ?? 'ไม่ระบุ';
        $statusLabel = $isAutoApproved ? 'อนุมัติอัตโนมัติ (เข้าใช้งานได้ทันที)' : 'รอการอนุมัติ';
        $targetUrl = $isAutoApproved
            ? Url::to(['/user/index'], true)
            : Url::to(['/user/index', 'status' => User::STATUS_INACTIVE], true);

        $fallbackText = implode("\n", [
            $isAutoApproved ? '✨ มีสมาชิกใหม่ (อนุมัติอัตโนมัติ)' : '🔔 มีคุณครูสมัครใช้งาน e-Office ใหม่',
            '',
            'ชื่อ-นามสกุล: ' . $newTeacher->displayName(),
            'ชื่อผู้ใช้: ' . $newTeacher->username,
            'เบอร์โทร: ' . ($newTeacher->phone ?: '-'),
            'กลุ่มงาน: ' . $deptName,
            'กลุ่มสาระฯ: ' . ($newTeacher->learning_area ?: '-'),
            'สถานะ: ' . $statusLabel,
            '',
            'ดูรายละเอียดได้ที่: ' . $targetUrl,
        ]);

        foreach ($admins as $admin) {
            $sent = $this->pushFlex($admin->line_user_id, $altText, $flex);
            if (!$sent) {
                $this->pushText($admin->line_user_id, $fallbackText);
            }
        }
    }

    /**
     * แจ้งเตือนคุณครูเมื่อบัญชีผู้ใช้ได้รับการอนุมัติ
     */
    public function notifyTeacherApproved(User $teacher): bool
    {
        if (!SystemSetting::isLineNotifyEnabled()) {
            return false;
        }
        if ($teacher->line_user_id === null || $teacher->line_user_id === '') {
            return false;
        }

        $altText = '🎉 บัญชี e-Office ของคุณได้รับการอนุมัติแล้ว';
        $flex = $this->buildTeacherApprovedFlex($teacher);

        $sent = $this->pushFlex($teacher->line_user_id, $altText, $flex);
        if (!$sent) {
            $lines = [
                '🎉 บัญชี e-Office ของคุณได้รับการอนุมัติแล้ว',
                '',
                'ยินดีต้อนรับคุณครู ' . $teacher->displayName(),
                'กลุ่มงาน: ' . ($teacher->department?->name ?? 'ทั่วไป'),
                'กลุ่มสาระฯ: ' . ($teacher->learning_area ?: '-'),
                'บทบาท: ' . $teacher->roleLabel(),
                '',
                'ท่านสามารถเข้าสู่ระบบ e-Office ได้ทันทีที่: ' . Url::to(['/site/login'], true),
            ];
            return $this->pushText($teacher->line_user_id, implode("\n", $lines));
        }

        return true;
    }

    /**
     * ส่ง Flex Message แบบ Push ไปยังผู้รับ
     */
    public function pushFlex(string $lineUserId, string $altText, array $flexContents): bool
    {
        return $this->send('/message/push', [
            'to' => $lineUserId,
            'messages' => [
                [
                    'type' => 'flex',
                    'altText' => mb_substr($altText, 0, 400, 'UTF-8'),
                    'contents' => $flexContents,
                ],
            ],
        ]);
    }

    /**
     * ตอบกลับ Flex Message แบบ Reply
     */
    public function replyFlex(string $replyToken, string $altText, array $flexContents): bool
    {
        return $this->send('/message/reply', [
            'replyToken' => $replyToken,
            'messages' => [
                [
                    'type' => 'flex',
                    'altText' => mb_substr($altText, 0, 400, 'UTF-8'),
                    'contents' => $flexContents,
                ],
            ],
        ]);
    }

    public function pushText(string $lineUserId, string $text): bool
    {
        return $this->send('/message/push', [
            'to' => $lineUserId,
            'messages' => [
                [
                    'type' => 'text',
                    'text' => $text,
                ],
            ],
        ]);
    }

    public function replyText(string $replyToken, string $text): bool
    {
        return $this->send('/message/reply', [
            'replyToken' => $replyToken,
            'messages' => [
                [
                    'type' => 'text',
                    'text' => $text,
                ],
            ],
        ]);
    }

    public function validateSignature(string $body, ?string $signature): bool
    {
        if ($signature === null || trim($signature) === '') {
            return false;
        }

        $trimmedSig = trim($signature);

        // รองรับทั้ง Channel Secret หลัก และ Login Secret (กรณีสลับกัน) หรือ Dev Secret
        $candidates = array_unique(array_filter([
            trim((string) (Yii::$app->params['line.channelSecret'] ?? '')),
            trim((string) (Yii::$app->params['line.loginChannelSecret'] ?? '')),
            'f3fb3556ede3d792f232a2ccee56d521',
        ]));

        foreach ($candidates as $secret) {
            if ($secret === '') {
                continue;
            }
            $calculated = base64_encode(hash_hmac('sha256', $body, $secret, true));
            if (hash_equals($calculated, $trimmedSig)) {
                return true;
            }
        }

        return false;
    }

    /**
     * สร้าง Header มาตรฐานแบบ 2 บรรทัดพร้อม Gradient และ Badge สำหรับทุก Flex Card ของระบบ e-Office
     */
    private function buildFlexHeader(
        string $overline,
        string $title,
        string $startColor,
        string $endColor,
        string $badgeText = '',
        string $badgeBg = '#FFFFFF38',
        string $badgeColor = '#ffffff'
    ): array {
        $contents = [
            [
                'type' => 'box',
                'layout' => 'vertical',
                'flex' => 4,
                'contents' => [
                    [
                        'type' => 'text',
                        'text' => $overline !== '' ? $overline : 'e-OFFICE',
                        'size' => 'xxs',
                        'weight' => 'bold',
                        'color' => '#FFFFFFCC',
                        'wrap' => false,
                    ],
                    [
                        'type' => 'text',
                        'text' => $title !== '' ? $title : 'แจ้งเตือนระบบ',
                        'size' => 'md',
                        'weight' => 'bold',
                        'color' => '#ffffff',
                        'margin' => 'xs',
                        'wrap' => true,
                    ],
                ],
            ],
        ];

        if ($badgeText !== '') {
            $contents[] = [
                'type' => 'box',
                'layout' => 'vertical',
                'backgroundColor' => $badgeBg,
                'cornerRadius' => '99px',
                'paddingStart' => '10px',
                'paddingEnd' => '10px',
                'paddingTop' => '3px',
                'paddingBottom' => '3px',
                'flex' => 0,
                'contents' => [
                    [
                        'type' => 'text',
                        'text' => $badgeText,
                        'color' => $badgeColor,
                        'size' => 'xxs',
                        'weight' => 'bold',
                        'align' => 'center',
                    ],
                ],
            ];
        }

        return [
            'type' => 'box',
            'layout' => 'horizontal',
            'alignItems' => 'center',
            'spacing' => 'sm',
            'paddingAll' => '14px',
            'background' => [
                'type' => 'linearGradient',
                'angle' => '135deg',
                'startColor' => $startColor,
                'endColor' => $endColor,
            ],
            'contents' => $contents,
        ];
    }

    /**
     * สร้าง Callout Box ไฮไลต์ข้อความ (คำสั่งการ / ความเห็นรอง ผอ. / เหตุผลส่งกลับ)
     */
    private function buildFlexCallout(
        string $title,
        string $body,
        string $bgColor,
        string $borderColor,
        string $titleColor,
        string $bodyColor
    ): array {
        return [
            'type' => 'box',
            'layout' => 'vertical',
            'margin' => 'md',
            'paddingAll' => '10px',
            'backgroundColor' => $bgColor,
            'cornerRadius' => 'md',
            'borderColor' => $borderColor,
            'borderWidth' => '1px',
            'contents' => [
                [
                    'type' => 'text',
                    'text' => $title,
                    'size' => 'xs',
                    'color' => $titleColor,
                    'weight' => 'bold',
                ],
                [
                    'type' => 'text',
                    'text' => $body,
                    'size' => 'xs',
                    'color' => $bodyColor,
                    'wrap' => true,
                    'margin' => 'xs',
                ],
            ],
        ];
    }

    /**
     * สร้าง Flex Bubble สำหรับการแจ้งเตือนกระบวนการหนังสือรับทุกบทบาท
     * (ธุรการถูกส่งกลับแก้ไข, ผู้ตรวจสอบ/อนุมัติ, รอง/ผู้ช่วย ผอ. ลงความเห็น, ผอ. พิจารณาสั่งการ)
     */
    public function buildDocumentWorkflowFlex(
        User $recipient,
        Document $document,
        User $actor,
        string $title,
        string $message = ''
    ): array {
        $viewUrl = $this->normalizeHttpsUrl(Url::to(['/document/view', 'id' => $document->id], true));
        $actorName = $actor->displayName() . ($actor->roleLabel() ? ' (' . $actor->roleLabel() . ')' : '');
        $urgency = $document->urgency;

        $urgencyBadge = match ($urgency) {
            Document::URGENCY_MOST_URGENT => ['label' => 'ด่วนที่สุด', 'bg' => '#fee2e2', 'color' => '#991b1b', 'urgent' => true],
            Document::URGENCY_VERY_URGENT => ['label' => 'ด่วนมาก', 'bg' => '#fee2e2', 'color' => '#dc2626', 'urgent' => true],
            Document::URGENCY_URGENT => ['label' => 'ด่วน', 'bg' => '#fef3c7', 'color' => '#b45309', 'urgent' => false],
            default => ['label' => 'ปกติ', 'bg' => '#dbeafe', 'color' => '#1d4ed8', 'urgent' => false],
        };

        $isReturn = str_contains($title, 'ส่งกลับ') || str_contains($title, 'แก้ไข') || $recipient->role === User::ROLE_OFFICER;
        $isDirectorStage = str_contains($title, 'พิจารณาสั่งการ') || $recipient->role === User::ROLE_DIRECTOR;
        $isApproverStage = !$isReturn && !$isDirectorStage && (str_contains($title, 'รอการตรวจสอบ') || str_contains($title, 'ตรวจสอบ/อนุมัติ'));

        if ($isReturn) {
            $theme = [
                'overline' => 'e-OFFICE • แจ้งแก้ไข',
                'headerTitle' => 'หนังสือรับถูกส่งกลับให้แก้ไข',
                'start' => '#b45309',
                'end' => '#d97706',
                'badgeText' => 'ต้องแก้ไข',
                'badgeBg' => '#fef3c7',
                'badgeColor' => '#92400e',
                'actorLabel' => 'ส่งกลับโดย',
                'calloutTitle' => '💬 เหตุผลที่ส่งกลับ:',
                'calloutBg' => '#fffbeb',
                'calloutBorder' => '#fde68a',
                'calloutTitleColor' => '#92400e',
                'calloutBodyColor' => '#78350f',
                'buttonLabel' => '✏️ เปิดแก้ไขเอกสาร',
                'buttonColor' => '#d97706',
            ];
        } elseif ($isDirectorStage) {
            $theme = [
                'overline' => 'e-OFFICE • หนังสือเข้า',
                'headerTitle' => 'เสนอ ผอ. พิจารณาสั่งการ',
                'start' => $urgencyBadge['urgent'] ? '#991b1b' : '#0f3d91',
                'end' => $urgencyBadge['urgent'] ? '#dc2626' : '#1e40af',
                'badgeText' => $urgencyBadge['label'],
                'badgeBg' => $urgencyBadge['bg'],
                'badgeColor' => $urgencyBadge['color'],
                'actorLabel' => 'เสนอโดย',
                'calloutTitle' => '💬 ความเห็นรอง ผอ.:',
                'calloutBg' => '#eff6ff',
                'calloutBorder' => '#bfdbfe',
                'calloutTitleColor' => '#1e40af',
                'calloutBodyColor' => '#1e3a8a',
                'buttonLabel' => '📌 เปิดพิจารณาสั่งการ',
                'buttonColor' => $urgencyBadge['urgent'] ? '#dc2626' : '#1e40af',
            ];
        } elseif ($isApproverStage) {
            $theme = [
                'overline' => 'e-OFFICE • หนังสือเข้า',
                'headerTitle' => 'รอการตรวจสอบ / อนุมัติ',
                'start' => $urgencyBadge['urgent'] ? '#b91c1c' : '#3730a3',
                'end' => $urgencyBadge['urgent'] ? '#dc2626' : '#4f46e5',
                'badgeText' => $urgencyBadge['label'],
                'badgeBg' => $urgencyBadge['urgent'] ? '#fee2e2' : '#e0e7ff',
                'badgeColor' => $urgencyBadge['urgent'] ? '#dc2626' : '#3730a3',
                'actorLabel' => 'ลงรับโดย',
                'calloutTitle' => '💬 หมายเหตุ:',
                'calloutBg' => '#f8fafc',
                'calloutBorder' => '#e2e8f0',
                'calloutTitleColor' => '#334155',
                'calloutBodyColor' => '#1e293b',
                'buttonLabel' => '✅ ตรวจสอบและอนุมัติ',
                'buttonColor' => '#4f46e5',
            ];
        } else {
            // รอง ผอ. / ผู้ช่วย ผอ. เสนอลงความเห็น
            $theme = [
                'overline' => 'e-OFFICE • หนังสือเข้า',
                'headerTitle' => 'เสนอเพื่อลงความเห็น',
                'start' => $urgencyBadge['urgent'] ? '#b91c1c' : '#1e40af',
                'end' => $urgencyBadge['urgent'] ? '#dc2626' : '#2563eb',
                'badgeText' => $urgencyBadge['label'],
                'badgeBg' => $urgencyBadge['bg'],
                'badgeColor' => $urgencyBadge['color'],
                'actorLabel' => 'ตรวจโดย',
                'calloutTitle' => '💬 หมายเหตุ:',
                'calloutBg' => '#eff6ff',
                'calloutBorder' => '#bfdbfe',
                'calloutTitleColor' => '#1e40af',
                'calloutBodyColor' => '#1e3a8a',
                'buttonLabel' => '✍️ เปิดลงความเห็น',
                'buttonColor' => '#2563eb',
            ];
        }

        $kvRows = [
            $this->createKeyValueRow('เลขรับ', $document->receive_no ?: '-', true),
            $this->createKeyValueRow('จาก', $document->sender ?: '-'),
            $this->createKeyValueRow($theme['actorLabel'], $actorName),
        ];
        if (!empty($document->due_date)) {
            $kvRows[] = $this->createKeyValueRow('ครบกำหนด', $this->formatThaiDate($document->due_date), true);
        }

        $bodyContents = [
            [
                'type' => 'text',
                'text' => $document->subject ?: '-',
                'weight' => 'bold',
                'size' => 'sm',
                'wrap' => true,
                'color' => '#0f172a',
                'maxLines' => 4,
            ],
            [
                'type' => 'separator',
                'margin' => 'md',
                'color' => '#e2e8f0',
            ],
            [
                'type' => 'box',
                'layout' => 'vertical',
                'margin' => 'md',
                'spacing' => 'sm',
                'contents' => $kvRows,
            ],
        ];

        if (trim($message) !== '') {
            $bodyContents[] = $this->buildFlexCallout(
                $theme['calloutTitle'],
                trim($message),
                $theme['calloutBg'],
                $theme['calloutBorder'],
                $theme['calloutTitleColor'],
                $theme['calloutBodyColor']
            );
        }

        return [
            'type' => 'bubble',
            'size' => 'mega',
            'header' => $this->buildFlexHeader(
                $theme['overline'],
                $theme['headerTitle'],
                $theme['start'],
                $theme['end'],
                $theme['badgeText'],
                $theme['badgeBg'],
                $theme['badgeColor']
            ),
            'body' => [
                'type' => 'box',
                'layout' => 'vertical',
                'paddingAll' => '16px',
                'contents' => $bodyContents,
            ],
            'footer' => [
                'type' => 'box',
                'layout' => 'vertical',
                'paddingAll' => '12px',
                'paddingTop' => '0px',
                'contents' => [
                    [
                        'type' => 'button',
                        'style' => 'primary',
                        'color' => $theme['buttonColor'],
                        'height' => 'sm',
                        'action' => [
                            'type' => 'uri',
                            'label' => $theme['buttonLabel'],
                            'uri' => $viewUrl,
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * สร้าง Flex Bubble สำหรับข้อความสรุปรวมรอบ 11:00 / 15:00 น. (Digest)
     * ใช้ 1 โควตาต่อคนต่อรอบ พร้อมการ์ดรายการย่อยและปุ่มเข้าโต๊ะทำงานของฉัน
     *
     * @param LineNotificationQueue[] $activeItems
     */
    public function buildDigestFlex(User $recipient, array $activeItems, string $workbenchUrl): array
    {
        $count = count($activeItems);
        $timeStr = date('H:i');
        $dateStr = $this->formatThaiDate(date('Y-m-d')) . ' • ' . $timeStr . ' น.';

        $isActingDirector = SystemSetting::isActingDirector()
            && (int) $recipient->id === (int) SystemSetting::getActingDirectorUserId();

        if ($recipient->role === User::ROLE_DIRECTOR || $isActingDirector) {
            $headerTitle = 'งานรอพิจารณาสั่งการ';
        } elseif ($recipient->role === User::ROLE_STAFF) {
            $headerTitle = 'งานกลุ่มงานรอดำเนินการ';
        } else {
            $headerTitle = 'หนังสือรอรับทราบของท่าน';
        }

        $maxPreview = 5;
        $itemBoxes = [];
        foreach (array_slice($activeItems, 0, $maxPreview) as $idx => $it) {
            $num = (string) ($idx + 1);
            $subj = mb_strimwidth((string) ($it->subject ?: '-'), 0, 90, '...', 'UTF-8');

            if ($it->ref_type === LineNotificationQueue::REF_MEMO) {
                $tagLabel = 'e-Memo • ' . mb_strimwidth((string) ($it->title ?: 'รอพิจารณา'), 0, 32, '...', 'UTF-8');
                $tagBg = '#ccfbf1';
                $tagColor = '#0f766e';
            } elseif ($it->event_type === LineNotificationQueue::EVENT_DOCUMENT_ASSIGNED) {
                $tagLabel = 'ได้รับมอบหมายงานใหม่';
                $tagBg = $recipient->role === User::ROLE_STAFF ? '#dcfce7' : '#dbeafe';
                $tagColor = $recipient->role === User::ROLE_STAFF ? '#15803d' : '#1d4ed8';
            } else {
                $tagLabel = 'หนังสือเข้า • ' . mb_strimwidth((string) ($it->title ?: 'รอดำเนินการ'), 0, 32, '...', 'UTF-8');
                $tagBg = '#dbeafe';
                $tagColor = '#1d4ed8';
            }

            $itemBoxes[] = [
                'type' => 'box',
                'layout' => 'horizontal',
                'spacing' => 'sm',
                'paddingAll' => '10px',
                'backgroundColor' => '#f8fafc',
                'borderColor' => '#e2e8f0',
                'borderWidth' => '1px',
                'cornerRadius' => 'md',
                'contents' => [
                    [
                        'type' => 'box',
                        'layout' => 'vertical',
                        'width' => '22px',
                        'height' => '22px',
                        'backgroundColor' => '#1d4ed8',
                        'cornerRadius' => '99px',
                        'justifyContent' => 'center',
                        'alignItems' => 'center',
                        'flex' => 0,
                        'contents' => [
                            [
                                'type' => 'text',
                                'text' => $num,
                                'size' => 'xxs',
                                'weight' => 'bold',
                                'color' => '#ffffff',
                                'align' => 'center',
                            ],
                        ],
                    ],
                    [
                        'type' => 'box',
                        'layout' => 'vertical',
                        'flex' => 1,
                        'spacing' => 'xs',
                        'contents' => [
                            [
                                'type' => 'text',
                                'text' => $subj,
                                'size' => 'xs',
                                'weight' => 'bold',
                                'color' => '#0f172a',
                                'wrap' => true,
                                'maxLines' => 2,
                            ],
                            [
                                'type' => 'box',
                                'layout' => 'horizontal',
                                'contents' => [
                                    [
                                        'type' => 'box',
                                        'layout' => 'vertical',
                                        'backgroundColor' => $tagBg,
                                        'cornerRadius' => 'sm',
                                        'paddingStart' => '6px',
                                        'paddingEnd' => '6px',
                                        'paddingTop' => '2px',
                                        'paddingBottom' => '2px',
                                        'flex' => 0,
                                        'contents' => [
                                            [
                                                'type' => 'text',
                                                'text' => $tagLabel,
                                                'size' => 'xxs',
                                                'weight' => 'bold',
                                                'color' => $tagColor,
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ];
        }

        $bodyContents = [
            [
                'type' => 'text',
                'text' => 'อัปเดตล่าสุด ' . $dateStr,
                'size' => 'xs',
                'color' => '#64748b',
            ],
            [
                'type' => 'box',
                'layout' => 'vertical',
                'margin' => 'md',
                'spacing' => 'sm',
                'contents' => $itemBoxes,
            ],
        ];

        if ($count > $maxPreview) {
            $more = $count - $maxPreview;
            $bodyContents[] = [
                'type' => 'text',
                'text' => "...และอีก {$more} เรื่องในระบบ",
                'size' => 'xs',
                'color' => '#64748b',
                'align' => 'center',
                'margin' => 'md',
            ];
        }

        return [
            'type' => 'bubble',
            'size' => 'mega',
            'header' => $this->buildFlexHeader(
                "e-OFFICE • สรุปรอบ {$timeStr} น.",
                $headerTitle,
                '#0f3d91',
                '#1d4ed8',
                "{$count} เรื่อง",
                '#FFFFFF38',
                '#ffffff'
            ),
            'body' => [
                'type' => 'box',
                'layout' => 'vertical',
                'paddingAll' => '14px',
                'contents' => $bodyContents,
            ],
            'footer' => [
                'type' => 'box',
                'layout' => 'vertical',
                'paddingAll' => '12px',
                'paddingTop' => '0px',
                'contents' => [
                    [
                        'type' => 'button',
                        'style' => 'primary',
                        'color' => '#1d4ed8',
                        'height' => 'sm',
                        'action' => [
                            'type' => 'uri',
                            'label' => '📋 เปิดโต๊ะทำงานของฉัน',
                            'uri' => $workbenchUrl,
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * สร้าง Flex Bubble สำหรับงานหนังสือเข้าที่ได้รับมอบหมาย
     */
    public function buildAssignedDocumentFlex(Document $document, User $actor, string $instruction = ''): array
    {
        $urgency = $document->urgency;
        $urgencyTheme = match ($urgency) {
            Document::URGENCY_MOST_URGENT => [
                'start' => '#991b1b',
                'end' => '#dc2626',
                'badgeBg' => '#fee2e2',
                'badgeColor' => '#991b1b',
                'label' => 'ด่วนที่สุด',
            ],
            Document::URGENCY_VERY_URGENT => [
                'start' => '#b91c1c',
                'end' => '#dc2626',
                'badgeBg' => '#fee2e2',
                'badgeColor' => '#dc2626',
                'label' => 'ด่วนมาก',
            ],
            Document::URGENCY_URGENT => [
                'start' => '#b45309',
                'end' => '#d97706',
                'badgeBg' => '#fef3c7',
                'badgeColor' => '#b45309',
                'label' => 'ด่วน',
            ],
            default => [
                'start' => '#0f5ed7',
                'end' => '#1d4ed8',
                'badgeBg' => '#dbeafe',
                'badgeColor' => '#1d4ed8',
                'label' => 'ปกติ',
            ],
        };

        $viewUrl = $this->normalizeHttpsUrl(Url::to(['/document/view', 'id' => $document->id], true));
        $senderName = $actor->displayName() . ($actor->roleLabel() ? ' (' . $actor->roleLabel() . ')' : '');

        $kvRows = [
            $this->createKeyValueRow('เลขรับ', $document->receive_no ?: '-', true),
            $this->createKeyValueRow('จาก', $document->sender ?: '-'),
            $this->createKeyValueRow('ผู้มอบหมาย', $senderName),
        ];
        if (!empty($document->due_date)) {
            $kvRows[] = $this->createKeyValueRow('ครบกำหนด', $this->formatThaiDate($document->due_date), true);
        }

        $bodyContents = [
            [
                'type' => 'text',
                'text' => $document->subject ?: '-',
                'weight' => 'bold',
                'size' => 'sm',
                'wrap' => true,
                'color' => '#0f172a',
                'maxLines' => 4,
            ],
            [
                'type' => 'separator',
                'margin' => 'md',
                'color' => '#e2e8f0',
            ],
            [
                'type' => 'box',
                'layout' => 'vertical',
                'margin' => 'md',
                'spacing' => 'sm',
                'contents' => $kvRows,
            ],
        ];

        if (trim($instruction) !== '') {
            $bodyContents[] = $this->buildFlexCallout(
                '📌 คำสั่งการ / มอบหมาย:',
                trim($instruction),
                '#f0fdf4',
                '#bbf7d0',
                '#166534',
                '#14532d'
            );
        }

        return [
            'type' => 'bubble',
            'size' => 'mega',
            'header' => $this->buildFlexHeader(
                'e-OFFICE • หนังสือเข้า',
                'คุณได้รับมอบหมายงานใหม่',
                $urgencyTheme['start'],
                $urgencyTheme['end'],
                $urgencyTheme['label'],
                $urgencyTheme['badgeBg'],
                $urgencyTheme['badgeColor']
            ),
            'body' => [
                'type' => 'box',
                'layout' => 'vertical',
                'paddingAll' => '16px',
                'contents' => $bodyContents,
            ],
            'footer' => [
                'type' => 'box',
                'layout' => 'vertical',
                'paddingAll' => '12px',
                'paddingTop' => '0px',
                'contents' => [
                    [
                        'type' => 'button',
                        'style' => 'primary',
                        'color' => '#0f5ed7',
                        'height' => 'sm',
                        'action' => [
                            'type' => 'uri',
                            'label' => '📄 เปิดอ่านหนังสือ',
                            'uri' => $viewUrl,
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * สร้าง Flex Bubble สำหรับบันทึกข้อความ e-Memo
     */
    public function buildMemoFlex(Memo $memo, User $actor, string $message): array
    {
        $viewUrl = $this->normalizeHttpsUrl(Url::to(['/memo/view', 'id' => $memo->id], true));
        $statusLabel = Memo::statusOptions()[$memo->status] ?? $memo->status;
        $actorName = $actor->displayName() . ($actor->roleLabel() ? ' (' . $actor->roleLabel() . ')' : '');

        $bodyContents = [
            [
                'type' => 'text',
                'text' => $memo->subject ?: '-',
                'weight' => 'bold',
                'size' => 'sm',
                'wrap' => true,
                'color' => '#0f172a',
                'maxLines' => 4,
            ],
            [
                'type' => 'separator',
                'margin' => 'md',
                'color' => '#e2e8f0',
            ],
            [
                'type' => 'box',
                'layout' => 'vertical',
                'margin' => 'md',
                'spacing' => 'sm',
                'contents' => [
                    $this->createKeyValueRow('เลขที่บันทึก', $memo->memo_no ?: 'ฉบับร่าง', true),
                    $this->createKeyValueRow('ผู้ดำเนินการ', $actorName),
                    $this->createKeyValueRow('กลุ่มงาน', $memo->department?->name ?? 'ทั่วไป'),
                ],
            ],
        ];

        return [
            'type' => 'bubble',
            'size' => 'mega',
            'header' => $this->buildFlexHeader(
                'e-OFFICE • บันทึกข้อความ',
                $message !== '' ? $message : 'บันทึกข้อความเสนอพิจารณา',
                '#115e59',
                '#0f766e',
                $statusLabel ?: 'รอพิจารณา',
                '#ccfbf1',
                '#0f766e'
            ),
            'body' => [
                'type' => 'box',
                'layout' => 'vertical',
                'paddingAll' => '16px',
                'contents' => $bodyContents,
            ],
            'footer' => [
                'type' => 'box',
                'layout' => 'vertical',
                'paddingAll' => '12px',
                'paddingTop' => '0px',
                'contents' => [
                    [
                        'type' => 'button',
                        'style' => 'primary',
                        'color' => '#0f766e',
                        'height' => 'sm',
                        'action' => [
                            'type' => 'uri',
                            'label' => '📝 เปิดพิจารณาบันทึกข้อความ',
                            'uri' => $viewUrl,
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * สร้าง Flex Bubble สำหรับแจ้งเตือนการอนุมัติบัญชีผู้ใช้ครู
     */
    public function buildTeacherApprovedFlex(User $teacher): array
    {
        $loginUrl = $this->normalizeHttpsUrl(Url::to(['/site/login'], true));
        $deptName = $teacher->department?->name ?? 'ทั่วไป';

        return [
            'type' => 'bubble',
            'size' => 'mega',
            'header' => $this->buildFlexHeader(
                'e-OFFICE • สมาชิกใหม่',
                '🎉 อนุมัติบัญชีเรียบร้อยแล้ว',
                '#15803d',
                '#16a34a',
                'พร้อมใช้งาน',
                '#dcfce7',
                '#15803d'
            ),
            'body' => [
                'type' => 'box',
                'layout' => 'vertical',
                'paddingAll' => '16px',
                'contents' => [
                    [
                        'type' => 'text',
                        'text' => 'ยินดีต้อนรับคุณครู ' . $teacher->displayName(),
                        'weight' => 'bold',
                        'size' => 'sm',
                        'color' => '#0f172a',
                        'wrap' => true,
                    ],
                    [
                        'type' => 'text',
                        'text' => 'บัญชี e-Office ของท่านได้รับการอนุมัติเรียบร้อยแล้ว สามารถเข้าสู่ระบบเพื่อรับงานและสร้างบันทึกข้อความได้ทันที',
                        'size' => 'xs',
                        'color' => '#64748b',
                        'wrap' => true,
                        'margin' => 'sm',
                    ],
                    [
                        'type' => 'separator',
                        'margin' => 'md',
                        'color' => '#e2e8f0',
                    ],
                    [
                        'type' => 'box',
                        'layout' => 'vertical',
                        'margin' => 'md',
                        'spacing' => 'sm',
                        'contents' => array_values(array_filter([
                            $this->createKeyValueRow('ชื่อผู้ใช้', $teacher->username ?: '-', true),
                            $this->createKeyValueRow('กลุ่มงาน', $deptName),
                            !empty($teacher->learning_area) ? $this->createKeyValueRow('กลุ่มสาระฯ', $teacher->learning_area) : null,
                            $this->createKeyValueRow('บทบาท', $teacher->roleLabel()),
                        ])),
                    ],
                ],
            ],
            'footer' => [
                'type' => 'box',
                'layout' => 'vertical',
                'paddingAll' => '12px',
                'paddingTop' => '0px',
                'contents' => [
                    [
                        'type' => 'button',
                        'style' => 'primary',
                        'color' => '#16a34a',
                        'height' => 'sm',
                        'action' => [
                            'type' => 'uri',
                            'label' => '🔑 เข้าสู่ระบบ e-Office',
                            'uri' => $loginUrl,
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * สร้าง Flex Bubble สำหรับแจ้งเตือนแอดมินเมื่อมีครูสมัครใช้งานใหม่
     */
    public function buildAdminNewTeacherSignupFlex(User $newTeacher, bool $isAutoApproved = false): array
    {
        $reviewUrl = $isAutoApproved
            ? $this->normalizeHttpsUrl(Url::to(['/user/index'], true))
            : $this->normalizeHttpsUrl(Url::to(['/user/index', 'status' => User::STATUS_INACTIVE], true));
        $deptName = $newTeacher->department?->name ?? 'ไม่ระบุ';

        $headerTitle = $isAutoApproved ? '✨ สมาชิกใหม่ (อนุมัติอัตโนมัติ)' : '🔔 มีคุณครูสมัครใช้งานใหม่';
        $badgeText = $isAutoApproved ? 'อนุมัติแล้ว' : 'รออนุมัติ';
        $badgeColor = $isAutoApproved ? '#15803d' : '#b45309';
        $badgeBg = $isAutoApproved ? '#dcfce7' : '#fef3c7';
        $buttonLabel = $isAutoApproved ? '👥 ดูรายชื่อผู้ใช้งาน' : '🔍 ตรวจสอบและอนุมัติ';

        return [
            'type' => 'bubble',
            'size' => 'mega',
            'header' => $this->buildFlexHeader(
                'e-OFFICE • จัดการผู้ใช้งาน',
                $headerTitle,
                '#1e3a8a',
                '#2563eb',
                $badgeText,
                $badgeBg,
                $badgeColor
            ),
            'body' => [
                'type' => 'box',
                'layout' => 'vertical',
                'paddingAll' => '16px',
                'contents' => [
                    [
                        'type' => 'text',
                        'text' => $newTeacher->displayName() ?: '-',
                        'weight' => 'bold',
                        'size' => 'sm',
                        'color' => '#0f172a',
                        'wrap' => true,
                    ],
                    [
                        'type' => 'separator',
                        'margin' => 'md',
                        'color' => '#e2e8f0',
                    ],
                    [
                        'type' => 'box',
                        'layout' => 'vertical',
                        'margin' => 'md',
                        'spacing' => 'sm',
                        'contents' => array_values(array_filter([
                            $this->createKeyValueRow('ชื่อผู้ใช้', $newTeacher->username ?: '-', true),
                            $this->createKeyValueRow('เบอร์โทร', $newTeacher->phone ?: '-'),
                            $this->createKeyValueRow('กลุ่มงาน', $deptName),
                            !empty($newTeacher->learning_area) ? $this->createKeyValueRow('กลุ่มสาระฯ', $newTeacher->learning_area) : null,
                        ])),
                    ],
                ],
            ],
            'footer' => [
                'type' => 'box',
                'layout' => 'vertical',
                'paddingAll' => '12px',
                'paddingTop' => '0px',
                'contents' => [
                    [
                        'type' => 'button',
                        'style' => 'primary',
                        'color' => '#2563eb',
                        'height' => 'sm',
                        'action' => [
                            'type' => 'uri',
                            'label' => $buttonLabel,
                            'uri' => $reviewUrl,
                        ],
                    ],
                ],
            ],
        ];
    }

    private function createKeyValueRow(string $label, string $value, bool $bold = false): array
    {
        return [
            'type' => 'box',
            'layout' => 'baseline',
            'spacing' => 'sm',
            'contents' => [
                [
                    'type' => 'text',
                    'text' => $label,
                    'color' => '#64748b',
                    'size' => 'xs',
                    'flex' => 3,
                ],
                [
                    'type' => 'text',
                    'text' => $value,
                    'wrap' => true,
                    'color' => '#1e293b',
                    'size' => 'xs',
                    'flex' => 6,
                    'weight' => $bold ? 'bold' : 'regular',
                ],
            ],
        ];
    }

    private function formatThaiDate(?string $date): string
    {
        if (!$date) {
            return '-';
        }
        $ts = strtotime($date);
        if ($ts === false) {
            return $date;
        }
        $months = [
            1 => 'ม.ค.', 2 => 'ก.พ.', 3 => 'มี.ค.', 4 => 'เม.ย.',
            5 => 'พ.ค.', 6 => 'มิ.ย.', 7 => 'ก.ค.', 8 => 'ส.ค.',
            9 => 'ก.ย.', 10 => 'ต.ค.', 11 => 'พ.ย.', 12 => 'ธ.ค.',
        ];
        return (int) date('j', $ts) . ' ' . ($months[(int) date('n', $ts)] ?? '') . ' ' . ((int) date('Y', $ts) + 543);
    }

    private function normalizeHttpsUrl(string $url): string
    {
        if (str_starts_with($url, 'http://')) {
            return 'https://' . substr($url, 7);
        }
        return $url;
    }

    private function send(string $path, array $payload): bool
    {
        $token = (string) Yii::$app->params['line.channelAccessToken'];
        if ($token === '') {
            Yii::warning('LINE notification skipped: line.channelAccessToken is empty.', __METHOD__);
            return false;
        }

        $ch = curl_init($this->apiBase . $path);
        if ($ch === false) {
            Yii::warning('Unable to initialize cURL for LINE Messaging API.', __METHOD__);
            return false;
        }

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $token,
                'Content-Type: application/json',
            ],
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
            CURLOPT_TIMEOUT => 10,
        ]);

        $response = curl_exec($ch);
        $statusCode = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($response === false || $statusCode < 200 || $statusCode >= 300) {
            Yii::warning('LINE API request failed. status=' . $statusCode . ' error=' . $error . ' response=' . (string) $response, __METHOD__);
            return false;
        }

        return true;
    }
}
