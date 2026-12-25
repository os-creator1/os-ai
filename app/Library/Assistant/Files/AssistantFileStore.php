<?php

namespace App\Library\Assistant\Files;

use App\Library\Assistant\AssistantActionRefused;
use App\Library\Assistant\AssistantContext;
use App\Models\AssistantFile;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Csv\Reader;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Uploaded contact lists (CSV / TSV / XLSX). A file is private to one person in one Business, is kept on the local
 * disk for a day, and its cells are DATA: they are never executed, never treated as instructions, and never sent to a
 * model (only the column headings are).
 */
final class AssistantFileStore
{
    private const EXTENSIONS = ['csv', 'tsv', 'txt', 'xlsx', 'xls'];

    public function put(AssistantContext $context, UploadedFile $file): AssistantFile
    {
        $extension = mb_strtolower($file->getClientOriginalExtension());

        if (! in_array($extension, self::EXTENSIONS, true)) {
            throw new AssistantActionRefused('file_type', 'Upload a CSV or Excel file.');
        }

        if ($file->getSize() > (int) config('grove.files.max_bytes')) {
            throw new AssistantActionRefused('file_size', 'That file is too large.');
        }

        $this->purgeExpired($context);

        $uid = (string) Str::uuid();
        $path = 'grove/' . $context->business->id . '/' . $uid . '.' . $extension;
        Storage::disk('local')->put($path, (string) file_get_contents($file->getRealPath()));

        try {
            [$headers, $rows] = $this->parse($path);
        } catch (AssistantActionRefused $e) {
            Storage::disk('local')->delete($path);

            throw $e;
        }

        return AssistantFile::query()->create([
            'uid' => $uid,
            'business_id' => $context->business->id,
            'user_id' => $context->user->id,
            'original_name' => mb_substr(basename($file->getClientOriginalName()), 0, 191),
            'path' => $path,
            'size_bytes' => (int) $file->getSize(),
            'row_count' => count($rows),
            'headers' => $headers,
            'sha256' => (string) hash_file('sha256', $file->getRealPath()),
            'expires_at' => now()->addHours((int) config('grove.files.ttl_hours')),
        ]);
    }

    /** The file, only when it belongs to this person in this Business and has not expired. */
    public function find(AssistantContext $context, ?string $uid = null): AssistantFile
    {
        $query = AssistantFile::query()
            ->where('business_id', $context->business->id)
            ->where('user_id', $context->user->id)
            ->where('expires_at', '>', now())
            // Exports are for downloading; they are never picked up as the next file to import.
            ->where('path', 'not like', 'assistant-exports/%');

        $file = $uid !== null && $uid !== '' ? $query->where('uid', $uid)->first() : $query->orderByDesc('id')->first();

        return $file ?? throw new AssistantActionRefused('no_file', 'Attach the file first, then ask me to import it.');
    }

    /** @return array{0: array<int, string>, 1: array<int, array<int, string>>} headings and data rows */
    public function parse(string $path): array
    {
        $extension = mb_strtolower(pathinfo($path, PATHINFO_EXTENSION));

        try {
            if (in_array($extension, ['xlsx', 'xls'], true)) {
                $full = Storage::disk('local')->path($path);
                $info = \PhpOffice\PhpSpreadsheet\IOFactory::createReaderForFile($full)->listWorksheetInfo($full);

                if (((int) ($info[0]['totalRows'] ?? 0)) > 4 * (int) config('grove.files.max_rows')) {
                    throw new AssistantActionRefused('file_rows', 'That file has too many rows. Split it into smaller files.');
                }

                $sheets = Excel::toArray(new \stdClass(), $path, 'local');
                $table = $sheets[0] ?? [];
            } else {
                $csv = Reader::createFromString((string) Storage::disk('local')->get($path));
                $first = strtok((string) Storage::disk('local')->get($path), "\n") ?: '';
                $csv->setDelimiter($extension === 'tsv' || substr_count($first, "\t") > substr_count($first, ',') ? "\t" : (substr_count($first, ';') > substr_count($first, ',') ? ';' : ','));
                $table = [];

                foreach ($csv->getRecords() as $record) {
                    // Blank records never count, or they would push real rows past the limit and silently drop them.
                    if (trim(implode('', $record), " \t\r\n\x0B\u{FEFF}") === '') {
                        continue;
                    }

                    $table[] = array_values($record);

                    if (count($table) > (int) config('grove.files.max_rows') + 1) {
                        break;
                    }
                }
            }
        } catch (AssistantActionRefused $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new AssistantActionRefused('file_unreadable', "I couldn't read that file. Save it as CSV and try again.");
        }

        $clean = fn (array $row): array => array_map(fn ($cell): string => trim(preg_replace('/^\x{FEFF}/u', '', (string) $cell) ?? ''), array_values($row));
        $table = array_values(array_filter(array_map($clean, $table), fn (array $row): bool => implode('', $row) !== ''));

        if (count($table) < 2) {
            throw new AssistantActionRefused('file_empty', 'That file has no rows under the column headings.');
        }

        if (count($table) - 1 > (int) config('grove.files.max_rows')) {
            throw new AssistantActionRefused('file_rows', 'That file has too many rows. Split it into files of ' . config('grove.files.max_rows') . ' rows or fewer.');
        }

        $headers = array_map(fn (string $h): string => mb_substr($h, 0, 80), array_shift($table));

        return [$headers, $table];
    }

    private function purgeExpired(AssistantContext $context): void
    {
        AssistantFile::query()->where('business_id', $context->business->id)->where('expires_at', '<=', now())->get()->each(function (AssistantFile $file): void {
            Storage::disk('local')->delete($file->path);
            $file->delete();
        });
    }
}
