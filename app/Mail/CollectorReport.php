<?php

namespace App\Mail;

use App\Collector\Report;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Summary of one collector run: what was added, from which site, and which sites had nothing. */
class CollectorReport extends Mailable
{
    public function __construct(public int $runId, public Report $report) {}

    public function envelope(): Envelope
    {
        $t = $this->report->totals();
        return new Envelope(
            from: new Address(config('mail.from.address'), config('mail.from.name')),
            subject: sprintf('opentennis.rs – automatski dodato: %d mečeva, %d turnira/liga, %d terena, %d igrača',
                $t['matches'], $t['events'], $t['courts'], $t['players']),
        );
    }

    /** "2026-06-27" -> "Sub 27 Jun 2026" (the site's own day and month names, capitalized). */
    public static function date(?string $ymd): string
    {
        if (! $ymd || ! ($t = strtotime($ymd))) {
            return (string) $ymd;
        }
        $days = ['Ned', 'Pon', 'Uto', 'Sre', 'Čet', 'Pet', 'Sub'];
        $months = ['Jan', 'Feb', 'Mar', 'Apr', 'Maj', 'Jun', 'Jul', 'Avg', 'Sep', 'Okt', 'Nov', 'Dec'];
        return $days[(int) date('w', $t)] . ' ' . date('j', $t) . ' ' . $months[(int) date('n', $t) - 1] . ' ' . date('Y', $t);
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.collector.report',
            with: [
                'runId' => $this->runId,
                'totals' => $this->report->totals(),
                'groups' => $this->report->grouped(),
                'categories' => $this->report->categories,
            ],
        );
    }
}
