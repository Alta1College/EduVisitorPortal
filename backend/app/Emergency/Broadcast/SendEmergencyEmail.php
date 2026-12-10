<?php

/**
 * SPDX-FileCopyrightText: 2026 Simon Grant
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace App\Emergency\Broadcast;

use App\Emergency\RollCall;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * One emergency e-mail. A job each, so a slow mail server delays nobody else's message and the
 * outcome is recorded per person. A mail server error is recorded as failed, not retried. The
 * job itself is tried again only when it could not run: another worker held the message, or a
 * worker stopped part-way. If it never gets to run, failed() records the message as failed, so
 * it never stays "pending" for good (issue #15.4).
 */
class SendEmergencyEmail implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    public function __construct(public readonly int $notificationId) {}

    public function handle(): void
    {
        // Claim the message: the same row can be queued twice (a broadcast retry re-queues every
        // e-mail still pending), and two workers must never both send it. Whoever holds the lock
        // reads the status inside it, so a later job sees "sent" and stops.
        $lock = Cache::lock('emergency-email:'.$this->notificationId, $this->timeout + 30);

        if (! $lock->get()) {
            // Another worker is sending it now. Look again shortly: if that worker stopped, the
            // message is still pending and this job sends it.
            if ($this->job !== null && ! $this->job instanceof SyncJob) {
                $this->release(15);
            }

            return;
        }

        try {
            $this->sendClaimed();
        } finally {
            $lock->release();
        }
    }

    public function failed(?Throwable $exception): void
    {
        if ($exception !== null) {
            report($exception);
        }

        EmergencyNotification::query()->whereKey($this->notificationId)->where('status', EmergencyNotification::PENDING)
            ->update(['status' => EmergencyNotification::FAILED, 'error_code' => 'ERROR']);
    }

    private function sendClaimed(): void
    {
        $row = EmergencyNotification::query()->with(['visitor', 'rollCall.site'])->find($this->notificationId);

        if ($row === null || $row->status !== EmergencyNotification::PENDING) {
            return;
        }

        // The roll call ended meanwhile (a drill replaced by a real emergency, or an all-clear):
        // this message must not go out any more (issue #14).
        if ($row->rollCall !== null && $row->rollCall->ended_at !== null) {
            EmergencyNotification::cancelPending((int) $row->roll_call_id, EmergencyNotification::ENDED);

            return;
        }

        $email = (string) $row->visitor?->email;

        if ($row->rollCall === null || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $row->forceFill(['status' => EmergencyNotification::FAILED, 'error_code' => 'NO_EMAIL'])->save();

            return;
        }

        try {
            $mail = new EmergencyBroadcastMail((string) $row->rollCall->site->name, $row->rollCall->kind === RollCall::KIND_DRILL);
            Mail::to($email)->locale((string) config('app.locale'))->send($mail);
            $row->forceFill(['status' => EmergencyNotification::SENT])->save();
        } catch (Throwable $exception) {
            report($exception);
            Log::warning('emergency_email_failed', ['notification_id' => $row->getKey(), 'error' => class_basename($exception)]);
            $row->forceFill(['status' => EmergencyNotification::FAILED, 'error_code' => 'MAIL_ERROR'])->save();
        }
    }
}
