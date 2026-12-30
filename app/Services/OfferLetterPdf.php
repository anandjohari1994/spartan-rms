<?php

namespace App\Services;

use App\Support\OfferPdfDocument;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;

class OfferLetterPdf
{
    public const SALARY_COMPONENTS = ['basic' => 'Basic Salary', 'hra' => 'House Rent Allowance (HRA)', 'lta' => 'Leave Travel Allowance (LTA)', 'medical' => 'Medical Allowance', 'conveyance' => 'Conveyance Allowance', 'special' => 'Special Allowance', 'other' => 'Other Component', 'benefits' => "PF Contribution / Other Benefits, if applicable"];

    public function values(array $details): array
    {
        $values = $details;
        $values['notice_terms'] = 'The notice period is '.$details['notice_probation'].' during probation and '.$details['notice_confirmed'].' after confirmation, subject to the Employment Agreement and applicable law.';
        $values['working_terms'] = 'Regular working hours: '.$details['working_hours'].'. Weekly working days: '.$details['working_days'].'. Daily timings and rest breaks will be communicated by the Company.';
        foreach (['letter_date', 'joining_date'] as $key) {
            $values[$key] = Carbon::parse($details[$key])->format('d F Y');
        }
        $values['signature_date'] = Carbon::parse($details['letter_date'])->format('d/m/Y');
        $day = (int) $details['salary_payment_day'];
        $values['salary_payment_day'] = $day.(in_array($day % 100, [11, 12, 13]) ? 'th' : match ($day % 10) {
            1 => 'st', 2 => 'nd', 3 => 'rd', default => 'th'
        });
        if (isset($details['salary_calculation_version'])) {
            foreach ([...array_keys(self::SALARY_COMPONENTS), 'gross', 'ctc', ...((int) $details['salary_calculation_version'] >= 3 ? ['employee_pf', 'net'] : []), ...((int) $details['salary_calculation_version'] >= 4 ? ['professional_tax'] : [])] as $key) {
                foreach (['monthly', 'annual'] as $period) {
                    $values[$key.'_'.$period] = number_format((float) $details[$key.'_'.$period], 2);
                }
            }
            $values['monthly_gross'] = $values['gross_monthly'];
            $values['annual_ctc'] = number_format((float) $details['annual_package'], 2);

            return $values;
        }
        // Retain rendering compatibility with the original manually entered drafts.
        $gross = 0;
        foreach (self::SALARY_COMPONENTS as $key => $label) {
            $paise = (int) round((float) $details[$key.'_monthly'] * 100);
            if ($key !== 'benefits') {
                $gross += $paise;
            }
            $values[$key.'_monthly'] = number_format($paise / 100, 2);
            $values[$key.'_annual'] = number_format($paise * 12 / 100, 2);
        }
        $ctc = $gross + (int) round((float) $details['benefits_monthly'] * 100);
        $values['gross_monthly'] = $values['monthly_gross'] = number_format($gross / 100, 2);
        $values['gross_annual'] = number_format($gross * 12 / 100, 2);
        $values['ctc_monthly'] = number_format($ctc / 100, 2);
        $values['annual_ctc'] = number_format($ctc * 12 / 100, 2);

        return $values;
    }

    public function generate(array $details): string
    {
        $values = $this->values($details);
        $pdf = new OfferPdfDocument;
        $pdf->AddFont('Carlito', '', 'Carlito-Regular.ttf', true);
        $pdf->AddFont('Carlito', 'B', 'Carlito-Bold.ttf', true);
        $pdf->SetAutoPageBreak(false);
        $pdf->SetTitle('Conditional Offer of Employment - '.$details['candidate_name'], true);
        $pdf->SetAuthor('Spartan Infosoft Pvt. Ltd.', true);
        $pdf->setSourceFile(resource_path('offer-letters/conditional-offer.pdf'));
        $layout = json_decode(file_get_contents(resource_path('offer-letters/layout.json')), true, flags: JSON_THROW_ON_ERROR);
        foreach ($layout as $index => $page) {
            $pdf->AddPage('P', [$page['width'], $page['height']]);
            $pdf->useTemplate($pdf->importPage($index + 1));
            foreach ($page['entries'] as $entry) {
                $runs = array_map(fn ($run) => [...$run, 'text' => isset($run['key']) ? (string) ($values[$run['key']] ?? '') : $run['text']], $entry['runs']);
                $addressKeys = ['address_line_1', 'address_line_2', 'state', 'pin_code'];
                $entryKeys = array_column($entry['runs'], 'key');
                if (array_intersect($entryKeys, $addressKeys)) {
                    $present = array_filter(array_intersect_key($values, array_flip(array_intersect($entryKeys, $addressKeys))), fn ($value) => trim((string) $value) !== '');
                    if (! $present) {
                        $runs = [['text' => '', 'bold' => false]];
                    } elseif (in_array('state', $entryKeys, true) && in_array('pin_code', $entryKeys, true) && count($present) === 1) {
                        $runs = [['text' => (string) reset($present), 'bold' => false]];
                    } elseif (in_array('address_line_1', $entryKeys, true) || in_array('address_line_2', $entryKeys, true)) {
                        foreach ($runs as &$run) {
                            if (($run['text'] ?? '') === ',') {
                                $run['text'] = '';
                            }
                        }
                        unset($run);
                    }
                }
                if ($entry['multiline'] ?? false) {
                    $this->writeParagraph($pdf, $entry, $runs[0]['text'], $runs[0]['key']);
                    continue;
                }
                $size = $entry['size'];
                $width = function () use ($pdf, $runs, &$size): float {
                    $total = 0;
                    foreach ($runs as $run) {
                        $pdf->SetFont('Carlito', $run['bold'] ? 'B' : '', $size);
                        $total += $pdf->GetStringWidth($run['text']);
                    }

                    return $total;
                };
                $available = $entry['right'] - $entry['x'];
                $size = min($size, $size * $available / max(1, $width()));
                if ($size < 7.5) {
                    $key = collect($runs)->first(fn ($run) => isset($run['key']))['key'];
                    throw ValidationException::withMessages([$key => 'This text is too long for the reference letter layout. Please shorten it.']);
                }
                $pdf->SetFillColor(...($entry['background'] ?? [255, 255, 255]));
                $pdf->Rect($entry['x'] - .15, $entry['top'] - .5, $available + .3, $entry['bottom'] - $entry['top'] + 1, 'F');
                $pdf->SetTextColor(...($entry['color'] ?? [0, 0, 0]));
                $x = ($entry['align'] ?? 'left') === 'right' ? $entry['right'] - $width() : $entry['x'];
                $spaces = array_sum(array_map(fn ($run) => substr_count($run['text'], ' '), $runs));
                $spacing = ($entry['align'] ?? 'left') === 'justify' && $spaces > 0 ? max(0, $available - $width()) / $spaces : 0;
                foreach ($runs as $run) {
                    $pdf->SetFont('Carlito', $run['bold'] ? 'B' : '', $size);
                    foreach (preg_split('/( )/', $run['text'], flags: PREG_SPLIT_DELIM_CAPTURE) as $part) {
                        $pdf->Text($x, $entry['baseline'], $part);
                        $x += $pdf->GetStringWidth($part) + ($part === ' ' ? $spacing : 0);
                    }
                }
            }
            if (isset($page['optional_clause'])) {
                // Resolve the reference's editorial choice without changing the surrounding clauses.
                $clause = $page['optional_clause'];
                $pdf->SetFillColor(255, 255, 255);
                $pdf->Rect($clause['x'] - .15, $clause['top'], $clause['right'] - $clause['x'] + .3, $clause['bottom'] - $clause['top'], 'F');
                if ($details['optional_clause'] === 'include') {
                    $pdf->SetTextColor(0, 0, 0);
                    $pdf->SetFont('Carlito', '', 10.5);
                    $pdf->SetXY($clause['x'], $clause['baseline'] - 10.35);
                    $pdf->MultiCell($clause['right'] - $clause['x'], 14.4, $clause['text']);
                }
            }
        }

        return $pdf->Output('S');
    }

    private function writeParagraph(OfferPdfDocument $pdf, array $entry, string $text, string $key): void
    {
        $field = match ($key) { 'notice_terms' => 'notice_probation', 'working_terms' => 'working_hours', default => $key };
        $pdf->SetFont('Carlito', '', 10.5);
        $width = $entry['right'] - $entry['x'];
        $lines = [];
        $line = '';
        foreach (preg_split('/\s+/u', trim($text)) as $word) {
            if ($pdf->GetStringWidth($word) > $width) {
                throw ValidationException::withMessages([$field => 'An employment term contains a word too long for the letter. Please shorten it.']);
            }
            $next = $line === '' ? $word : $line.' '.$word;
            if ($pdf->GetStringWidth($next) > $width) {
                $lines[] = $line;
                $line = $word;
            } else {
                $line = $next;
            }
        }
        $lines[] = $line;
        if (count($lines) > $entry['max_lines']) {
            throw ValidationException::withMessages([$field => 'These employment terms are too long for the letter. Please shorten them and preview again.']);
        }
        $pdf->SetFillColor(255, 255, 255);
        $pdf->Rect($entry['x'] - .15, $entry['top'] - .5, $width + .3, $entry['bottom'] - $entry['top'] + 1, 'F');
        $pdf->SetTextColor(0, 0, 0);
        foreach ($lines as $index => $line) {
            $spaceCount = substr_count($line, ' ');
            $extra = $index < count($lines) - 1 && $spaceCount > 0 ? ($width - $pdf->GetStringWidth($line)) / $spaceCount : 0;
            $x = $entry['x'];
            foreach (explode(' ', $line) as $word) {
                $pdf->Text($x, $entry['baseline'] + $index * 14.4, $word);
                $x += $pdf->GetStringWidth($word.' ') + $extra;
            }
        }
    }
}
