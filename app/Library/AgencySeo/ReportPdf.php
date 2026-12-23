<?php

namespace App\Library\AgencySeo;

/** The stored monthly report as a white-label PDF. A figure that was not measured is printed as not measured. */
final class ReportPdf
{
    public static function render(array $r): string
    {
        $pdf = new PdfDocument($r['brand']['accent'] ?? null);
        $n = fn (mixed $v): string => $v === null ? 'not measured' : (string) $v;

        $pdf->text($r['brand']['name'], 11, true);
        $pdf->heading($r['business_name'], 20);
        $pdf->text('Local SEO report · '.$r['month_label']);
        $pdf->rule();
        if (isset($r['summary'])) {
            $pdf->heading('Summary');
            $pdf->text($r['summary']);
        }

        $pdf->heading('Performance compared with the month before');
        $widths = [250, 120, 120];
        $pdf->row(['Measure', 'This month', 'Month before'], $widths, true);
        foreach (['visits' => 'Website visits from search', 'enquiries' => 'Enquiries from search', 'bookings' => 'Bookings from search'] as $key => $label) {
            $pdf->row([$label, $n($r['traffic'][$key] ?? null), $n($r['traffic_previous'][$key] ?? null)], $widths);
        }
        foreach (['clicks' => 'Google Search Console clicks', 'impressions' => 'Google Search Console impressions', 'position' => 'Google Search Console average position',
            'sessions' => 'Google Analytics organic sessions', 'conversions' => 'Google Analytics organic key events'] as $key => $label) {
            if (($r['google'][$key] ?? null) !== null || ($r['google_previous'][$key] ?? null) !== null) {
                $pdf->row([$label, $n($r['google'][$key] ?? null), $n($r['google_previous'][$key] ?? null)], $widths);
            }
        }

        $pdf->heading('Where you show on Google Maps');
        if (($r['keywords'] ?? []) === []) {
            $pdf->text('No searches are tracked yet.');
        } else {
            $pdf->row(['Search', 'Start of month', 'End of month'], $widths, true);
            foreach ($r['keywords'] as $k) {
                $pdf->row([$k['phrase'], $k['from'] === null ? 'Not shown' : '#'.$k['from'],
                    ! $k['checked'] ? 'Not checked' : ($k['to'] === null ? 'Not shown' : '#'.$k['to'])], $widths);
            }
        }
        foreach ($r['geo'] ?? [] as $keyword => $scan) {
            $pdf->text('Map grid "'.$keyword.'" ('.$scan['date'].'): in the top 3 at '.$n($scan['summary']['top3']).'% of '.$scan['summary']['measured'].' points.');
        }

        $pdf->heading('Work completed this month');
        foreach ($r['completed_work'] ?? [] as $work) {
            $pdf->bullet($work['title'].($work['verified'] ? ' (verified)' : ''));
        }
        $pdf->text($r['google_posts'].' Google posts, '.$r['google_photos'].' photos, '.$r['google_replies'].' review replies, '
            .$r['reviews_requested'].' review requests sent, '.$r['events_done'].' events added to the website.');

        $pdf->heading('Next month');
        foreach ($r['strategy'] ?? [] as $line) {
            $pdf->bullet($line);
        }
        if (($r['strategy'] ?? []) === []) {
            $pdf->text('Keep posting, collecting reviews and adding real events.');
        }

        return $pdf->output();
    }

    public static function filename(array $r): string
    {
        return \Illuminate\Support\Str::slug($r['business_name'].' seo report '.$r['month_label']).'.pdf';
    }
}
