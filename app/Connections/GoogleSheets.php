<?php

namespace App\Connections;

use App\Connections\Concerns\CapturesLeads;
use App\Models\Connection;
use App\Services\LeadCapture;
use Illuminate\Http\Request;

/** A small script in the company's own sheet sends each new row. It is made on Captured leads, Google Sheet. */
class GoogleSheets extends Provider
{
    use CapturesLeads;

    public function label(): string
    {
        return 'Google Sheets';
    }

    public function about(): string
    {
        return 'Turns new rows in a Google Sheet into leads. Useful for forms and agencies that write to a sheet.';
    }

    public function fields(): array
    {
        $hint = fn (string $example) => "The heading of this column in your sheet, for example \"{$example}\". Empty: Packo looks for it.";

        return ['name' => ['label' => 'Column with the name', 'hint' => $hint('Full name')], 'phone' => ['label' => 'Column with the phone number', 'hint' => $hint('Mobile')], 'email' => ['label' => 'Column with the email'],
            'pickup_city' => ['label' => 'Column with the pickup city'], 'drop_city' => ['label' => 'Column with the drop city'], 'move_date' => ['label' => 'Column with the moving date'], 'home_size' => ['label' => 'Column with the home size'],
            'requirements' => ['label' => 'Column with the message'], 'campaign' => ['label' => 'Column with the campaign'], 'ad' => ['label' => 'Column with the ad'], ...$this->sourceField()];
    }

    public function steps(): array
    {
        return ['Your sheet needs headings in its first row.', 'Match the columns below. Every other column is kept as a note on the lead.', 'Save, then open Captured leads, Google Sheet. Copy the script from there into your sheet and follow the steps on that page.'];
    }

    public function hasHook(): bool
    {
        return true;
    }

    public function authentic(Request $request, Connection $c): bool
    {
        return true; // Only the script in the company's own sheet knows the secret address.
    }

    public function events(Request $request, Connection $c): array
    {
        $sheet = mb_substr((string) $request->string('sheet'), 0, 100);
        $events = [];
        foreach (array_slice((array) $request->input('rows'), 0, 100) as $row) {
            if (is_array($row) && $row = array_filter(LeadCapture::scrub($row), fn ($v) => is_scalar($v) && trim((string) $v) !== '')) {
                // The same row twice is the same enquiry, even when the script could not mark it as sent.
                $events[] = [sha1((string) $request->string('id').json_encode($row)), ['sheet' => $sheet, 'row' => $row]];
            }
        }

        return $events;
    }

    protected function read(array $payload, Connection $c): array
    {
        $matched = [];
        foreach (['name', 'phone', 'email', 'pickup_city', 'drop_city', 'move_date', 'home_size', 'requirements', 'campaign', 'ad'] as $field) {
            $matched[$field] = $c->get($field);
        }

        return ['form' => $payload['sheet'] ?: null, ...LeadCapture::map($payload['row'], $matched)];
    }

    /** The script for the sheet. A row is sent once and then marked in the column "Packo". */
    public static function script(string $url): string
    {
        return str_replace('__URL__', json_encode($url, JSON_UNESCAPED_SLASHES), <<<'JS'
/**
 * Sends new rows of this sheet to Packo. Keep this script private: the address below is secret.
 * Run "startPacko" once. Rows that are already here are marked "Old" and not sent.
 */
const PACKO_URL = __URL__;
const MARK = 'Packo';

function startPacko() {
  const sheet = SpreadsheetApp.getActiveSpreadsheet().getActiveSheet();
  PropertiesService.getDocumentProperties().setProperty('packoSheet', String(sheet.getSheetId()));
  const column = markColumn(sheet);
  const rows = sheet.getLastRow() - 1;
  if (rows > 0) {
    const marks = sheet.getRange(2, column, rows, 1);
    marks.setValues(marks.getValues().map(function (m) { return [m[0] || 'Old']; }));
  }
  ScriptApp.getProjectTriggers().forEach(function (t) { if (t.getHandlerFunction() === 'sendToPacko') ScriptApp.deleteTrigger(t); });
  ScriptApp.newTrigger('sendToPacko').timeBased().everyMinutes(5).create();
  ScriptApp.newTrigger('sendToPacko').forSpreadsheet(SpreadsheetApp.getActiveSpreadsheet()).onFormSubmit().create();
}

function sendToPacko() {
  const lock = LockService.getDocumentLock();
  if (!lock.tryLock(1000)) return;
  try {
    const id = PropertiesService.getDocumentProperties().getProperty('packoSheet');
    const file = SpreadsheetApp.getActiveSpreadsheet();
    const sheet = file.getSheets().filter(function (s) { return String(s.getSheetId()) === id; })[0];
    if (!sheet || sheet.getLastRow() < 2) return;
    const mark = markColumn(sheet) - 1;
    const table = sheet.getDataRange().getValues();
    const heads = table[0];
    const rows = [];
    const places = [];
    for (let r = 1; r < table.length && rows.length < 50; r++) {
      if (table[r][mark]) continue;
      const row = {};
      heads.forEach(function (h, c) { if (c !== mark && String(h).trim() && table[r][c] !== '') row[String(h).trim()] = table[r][c]; });
      if (Object.keys(row).length) { rows.push(row); places.push(r + 1); }
    }
    if (!rows.length) return;
    const answer = UrlFetchApp.fetch(PACKO_URL, { method: 'post', contentType: 'application/json', payload: JSON.stringify({ id: file.getId() + ':' + id, sheet: sheet.getName(), rows: rows }), muteHttpExceptions: true });
    if (answer.getResponseCode() !== 200) throw new Error('Packo answered ' + answer.getResponseCode() + '. The rows are sent again in 5 minutes.');
    places.forEach(function (p) { sheet.getRange(p, mark + 1).setValue('Sent'); });
    SpreadsheetApp.flush();
  } finally {
    lock.releaseLock();
  }
}

function markColumn(sheet) {
  const width = Math.max(1, sheet.getLastColumn());
  const at = sheet.getRange(1, 1, 1, width).getValues()[0].map(function (h) { return String(h).trim(); }).indexOf(MARK);
  if (at >= 0) return at + 1;
  sheet.getRange(1, sheet.getLastColumn() + 1).setValue(MARK);
  return sheet.getLastColumn();
}
JS);
    }
}
