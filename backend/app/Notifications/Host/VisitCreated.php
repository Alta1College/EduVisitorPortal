<?php

/**
 * SPDX-FileCopyrightText: 2026 Jonathan Läpple and VisitorPortal contributors
 * SPDX-FileCopyrightText: 2026 Simon Grant
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace App\Notifications\Host;

use App\Mail\Host\VisitCreatedMail;
use App\Models\User;
use App\Models\Visit;
use App\Notifications\HostNotificationChannels;
use App\Teams\HostActivities;
use App\Teams\TeamsActivity;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

class VisitCreated extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * Fork: seconds between the queue's tries (--tries=3), so a Teams 429 or 5xx is retried after
     * a pause rather than at once (review 2026-12, L2).
     *
     * @var list<int>
     */
    public array $backoff = [30, 120];

    /**
     * Create a new notification instance.
     */
    public function __construct(
        protected Visit $visit,
        protected Collection $visitors,
    ) {}

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(User $notifiable): array
    {
        return HostNotificationChannels::for($notifiable); // Fork: e-mail and/or Teams
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(User $notifiable): Mailable
    {
        Log::channel('mail')->info('Notifying Host(User) per E-Mail, that a visit was created', [
            'user_id' => $notifiable->id,
            'visit_id' => $this->visit->id,
            'visitor_count' => $this->visitors->count(),
            'class' => get_class(),
        ]);

        return (new VisitCreatedMail($this->visit, $this->visitors, $notifiable))->to($notifiable->email);
    }

    /**
     * Fork: the Teams activity-feed alert (App\Teams\TeamsActivityChannel).
     */
    public function toTeams(User $notifiable): TeamsActivity
    {
        return HostActivities::visitCreated($notifiable, $this->visit, $this->visitors);
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            //
        ];
    }
}
