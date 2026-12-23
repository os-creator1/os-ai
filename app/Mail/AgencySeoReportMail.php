<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/** A monthly SEO report, sent only under the agency owner's standing authorization. */
class AgencySeoReportMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public readonly array $report, public readonly string $url, private readonly string $pdf) {}

    public function build(): static
    {
        return $this->subject($this->report['business_name'].' · SEO report for '.$this->report['month_label'])
            ->html('<p>'.e($this->report['summary'] ?? '').'</p><p>The full report is attached. You can also <a href="'.e($this->url).'">view it online</a>.</p><p>'.e($this->report['brand']['name']).'</p>')
            ->attachData($this->pdf, \App\Library\AgencySeo\ReportPdf::filename($this->report), ['mime' => 'application/pdf']);
    }
}
