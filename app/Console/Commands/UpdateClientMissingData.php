<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\College;
use App\Models\Cutoff;
use App\Models\SeatMatrix;
use App\Models\State;
use App\Models\Course;
use Illuminate\Support\Str;

class UpdateClientMissingData extends Command
{
    protected $signature = 'import:missing-data {--file= : Path to extracted_missing_sheets.json}';
    protected $description = 'Import reviewed and missing college data, fix state assignments, re-activate colleges, and update cutoffs';

    private $stateCache = [];
    private $allCollegesCache;

    public function handle(): int
    {
        $jsonFile = $this->option('file') ?: database_path('data/extracted_missing_sheets.json');

        if (!file_exists($jsonFile)) {
            $this->error("Data file not found at: {$jsonFile}");
            return self::FAILURE;
        }

        $this->info("Loading missing & reviewed data from: {$jsonFile}");
        $sheetsData = json_decode(file_get_contents($jsonFile), true);

        if (!$sheetsData || !is_array($sheetsData)) {
            $this->error("Invalid JSON format in {$jsonFile}");
            return self::FAILURE;
        }

        $this->stateCache = State::all()->keyBy(fn($s) => strtolower(trim($s->name)));
        $this->allCollegesCache = College::all();

        $mbbs = Course::firstOrCreate(
            ['slug' => 'mbbs'],
            ['name' => 'MBBS', 'level' => 'UG', 'duration' => '5.5 Years']
        );
        $courseId = $mbbs->id;

        $stats = [
            'matched' => 0,
            'created' => 0,
            'reactivated' => 0,
            'state_fixed' => 0,
            'cutoffs_created' => 0,
            'cutoffs_updated' => 0,
        ];

        $mapping = [
            'kerala' => 'Kerala', 'tamil_nadu' => 'Tamil Nadu', 'karnataka' => 'Karnataka',
            'andra_pradesh' => 'Andhra Pradesh', 'telangana' => 'Telangana', 'uttarakhand' => 'Uttarakhand',
            'bihar' => 'Bihar', 'jharkhand' => 'Jharkhand', 'gujarath' => 'Gujarat', 'meghalaya' => 'Meghalaya',
            'arunachal_pradesh' => 'Arunachal Pradesh', 'chandigrah' => 'Chandigarh', 'delhi' => 'Delhi',
            'tripura' => 'Tripura', 'rajasthan' => 'Rajasthan', 'haryana' => 'Haryana',
            'chhattisgarh' => 'Chhattisgarh', 'chattisgrah' => 'Chhattisgarh',
            'himachal_pradesh' => 'Himachal', 'odissa' => 'Odisha', 'madhya_pradesh' => 'Madhya Pradesh',
            'maharastra' => 'Maharashtra', 'sikkim' => 'Sikkim', 'goa' => 'Goa', 'manipur' => 'Manipur',
            'uttarpradesh' => 'Uttar Pradesh', 'jammu_kashmir' => 'Jammu & Kashmir', 'punjab' => 'Punjab',
            'mizoram' => 'Mizoram', 'west_bengal' => 'West Bengal', 'assam' => 'Assam', 'puducherry' => 'Pondicherry',
            'nagaland' => 'Nagaland', 'andaman_nicobar' => 'Andaman & Nicobar', 'dadra_nagar_haveli' => 'Dadra & Nagar Haveli',
        ];

        foreach ($sheetsData as $sheetName => $rows) {
            if (count($rows) < 2) continue;

            $stateName = 'Kerala';
            $stateId = 1;
            foreach ($mapping as $k => $v) {
                if (str_starts_with($sheetName, $k)) {
                    $stateName = $v;
                    $st = $this->stateCache->get(strtolower($v));
                    if ($st) $stateId = $st->id;
                    break;
                }
            }

            $this->line("────────────────────────────────────────────────────────────");
            $this->info("Processing sheet: {$sheetName} (Target State: {$stateName} [ID {$stateId}])");

            $headers = $rows[0];
            $colMap = $this->mapHeaders($headers);

            foreach (array_slice($rows, 1) as $row) {
                $rawName = $this->cleanText($row['A'] ?? '');
                if (!$rawName) continue;

                $typeVal = $this->cleanText($row[$colMap['type'] ?? ''] ?? '');
                $targetType = $this->mapCollegeType($sheetName, $typeVal);

                // Find matching college
                $college = $this->findCollege($rawName, $stateId);

                // Extract metadata
                $city = $this->cleanText($row[$colMap['city'] ?? ''] ?? '');
                $place = $this->cleanText($row[$colMap['location'] ?? ''] ?? '');
                $stateVal = $this->cleanText($row[$colMap['state'] ?? ''] ?? '');
                $fees = $this->cleanText($row[$colMap['fees_display'] ?? ''] ?? '');
                $mgmtFee = $this->cleanText($row[$colMap['management_fee'] ?? ''] ?? '');
                $nriFee = $this->cleanText($row[$colMap['nri_fee'] ?? ''] ?? '');
                $seats = (int)preg_replace('/[^0-9]/', '', (string)($row[$colMap['total_seats'] ?? ''] ?? ''));
                $beds = (int)preg_replace('/[^0-9]/', '', (string)($row[$colMap['bed_capacity'] ?? ''] ?? ''));
                $website = $this->cleanText($row[$colMap['college_website'] ?? ''] ?? '');
                $deanEmail = $this->extractEmail($row[$colMap['dean_email'] ?? ''] ?? '');
                $deanContact = $this->cleanContact($row[$colMap['dean_contact'] ?? ''] ?? '');
                $principalEmail = $this->extractEmail($row[$colMap['principal_email'] ?? ''] ?? '');
                $principalContact = $this->cleanContact($row[$colMap['principal_contact'] ?? ''] ?? '');
                $nodalEmail = $this->extractEmail($row[$colMap['nodal_email'] ?? ''] ?? '');
                $nodalContact = $this->cleanContact($row[$colMap['nodal_contact'] ?? ''] ?? '');

                // AIQ summary ranks
                $genRank = null; $obcRank = null; $scRank = null; $stRank = null;
                foreach ($colMap['cutoffs'] as $colLetter => $meta) {
                    if ($meta['year'] === 2025 && $meta['quota'] === 'AIQ') {
                        $val = (int)preg_replace('/[^0-9]/', '', (string)($row[$colLetter] ?? ''));
                        if ($val > 0) {
                            if ($meta['category'] === 'UR' && !$genRank) $genRank = $val;
                            if ($meta['category'] === 'OBC' && !$obcRank) $obcRank = $val;
                            if ($meta['category'] === 'SC' && !$scRank) $scRank = $val;
                            if ($meta['category'] === 'ST' && !$stRank) $stRank = $val;
                        }
                    }
                }

                $updateData = [
                    'state_id'     => $stateId,
                    'college_type' => $targetType,
                    'courses'      => 'MBBS',
                    'cutoff_year'  => '2025',
                    'is_active'    => 1, // ALWAYS ACTIVE
                ];
                if ($city) $updateData['city'] = $city;
                if ($place) $updateData['place'] = $place;
                if ($stateVal) $updateData['state'] = $stateVal;
                if ($fees) $updateData['college_fees'] = $fees;
                if ($mgmtFee) $updateData['management_fee'] = $mgmtFee;
                if ($nriFee) $updateData['nri_fee'] = $nriFee;
                if ($seats > 0) $updateData['total_seats'] = $seats;
                if ($beds > 0) $updateData['hospital_beds'] = $beds;
                if ($website) $updateData['website_link'] = $website;
                if ($deanEmail) $updateData['dean_email'] = $deanEmail;
                if ($deanContact) $updateData['dean_contact'] = $deanContact;
                if ($principalEmail) $updateData['principal_email'] = $principalEmail;
                if ($principalContact) $updateData['principal_contact'] = $principalContact;
                if ($nodalEmail) $updateData['nodal_email'] = $nodalEmail;
                if ($nodalContact) $updateData['nodal_contact'] = $nodalContact;
                if ($genRank) $updateData['general_rank'] = $genRank;
                if ($obcRank) $updateData['obc_rank'] = $obcRank;
                if ($scRank) $updateData['sc_rank'] = $scRank;
                if ($stRank) $updateData['st_rank'] = $stRank;

                if ($college) {
                    $stats['matched']++;
                    if ($college->is_active == 0) $stats['reactivated']++;
                    if ($college->state_id != $stateId) $stats['state_fixed']++;

                    College::withoutEvents(function() use ($college, $updateData) {
                        $college->update($updateData);
                    });
                    $this->line("  ✓ Matched & Activated: [ID {$college->college_id}] {$college->college_name}");
                } else {
                    $stats['created']++;
                    $updateData['college_name'] = $rawName;
                    $updateData['slug'] = Str::slug($rawName);
                    $college = College::withoutEvents(function() use ($updateData) {
                        return College::create($updateData);
                    });
                    $this->allCollegesCache->push($college);
                    $this->line("  + Created New: [ID {$college->college_id}] {$college->college_name}");
                }

                // Process Cutoffs
                $catCutoffs = [];
                foreach ($colMap['cutoffs'] as $colLetter => $meta) {
                    $val = trim((string)($row[$colLetter] ?? ''));
                    $rank = (int)preg_replace('/[^0-9]/', '', $val);
                    if ($rank > 0 && $rank < 2500000) {
                        if ($meta['year'] === 2025) {
                            $catCutoffs[$meta['category']] = $rank;
                        }
                        $cutoffRec = Cutoff::updateOrCreate(
                            [
                                'college_id' => $college->college_id,
                                'course_id'  => $courseId,
                                'year'       => $meta['year'],
                                'round'      => 'Final Round',
                                'quota'      => $meta['quota'],
                                'category'   => $meta['category'],
                            ],
                            [
                                'closing_rank' => $rank,
                            ]
                        );
                        if ($cutoffRec->wasRecentlyCreated) {
                            $stats['cutoffs_created']++;
                        } else {
                            $stats['cutoffs_updated']++;
                        }
                    }
                }

                if (!empty($catCutoffs)) {
                    College::withoutEvents(function() use ($college, $catCutoffs) {
                        $cur = $college->category_cutoffs ?: [];
                        $college->update(['category_cutoffs' => array_merge($cur, $catCutoffs)]);
                    });
                }

                if ($seats > 0) {
                    SeatMatrix::updateOrCreate(
                        [
                            'college_id' => $college->college_id,
                            'course_id'  => $courseId,
                            'category'   => 'UR',
                            'quota'      => 'AIQ',
                        ],
                        [
                            'total_seats' => $seats,
                        ]
                    );
                }
            }
        }

        // 2. Fix Kerala Spelling Mistakes
        $this->info("Fixing Kerala spelling mistakes...");
        $spellingFixes = [
            121 => ['college_name' => 'Government Medical College, Ernakulam', 'slug' => 'government-medical-college-ernakulam'],
            127 => ['college_name' => 'Government Medical College, Kannur', 'slug' => 'government-medical-college-kannur'],
            15  => ['college_name' => 'Government Medical College, Kottayam', 'slug' => 'government-medical-college-kottayam'],
            20  => ['college_name' => 'Government Medical College, Konni, Pathanamthitta', 'place' => 'Konni, Pathanamthitta', 'city' => 'Pathanamthitta', 'slug' => 'government-medical-college-konni-pathanamthitta'],
        ];
        foreach ($spellingFixes as $cid => $attrs) {
            $c = College::find($cid);
            if ($c) {
                $attrs['is_active'] = 1;
                $c->update($attrs);
                $this->line("  ✓ Fixed spelling: [ID {$cid}] {$attrs['college_name']}");
            }
        }

        // Ensure canonical Government Medical College, Thiruvananthapuram is active
        $tvm = College::find(7);
        if ($tvm) $tvm->update(['is_active' => 1, 'college_name' => 'Government Medical College, Thiruvananthapuram']);

        // 3. Ensure J&K GMC Srinagar exists and is active with cutoffs
        $this->info("Verifying J&K Government Medical College, Srinagar...");
        $gmcSgr = College::firstOrCreate(
            ['college_name' => 'Government Medical College, Srinagar'],
            [
                'slug' => 'government-medical-college-srinagar',
                'state_id' => 34,
                'college_type' => 0,
                'city' => 'Srinagar',
                'courses' => 'MBBS',
                'college_fees' => '₹26,250*',
                'total_seats' => 180,
                'hospital_beds' => 3150,
                'website_link' => 'https://www.gmcs.ac.in/',
                'is_active' => 1,
            ]
        );
        $gmcSgr->update(['is_active' => 1, 'state_id' => 34, 'college_type' => 0]);

        $baseJsonFile = database_path('data/extracted_sheets.json');
        if (file_exists($baseJsonFile)) {
            $baseJson = json_decode(file_get_contents($baseJsonFile), true);
            $jkRows = $baseJson['jammu_kashmir_govt'] ?? [];
            if (!empty($jkRows)) {
                $jkColMap = $this->mapHeaders($jkRows[0]);
                foreach (array_slice($jkRows, 1) as $r) {
                    if (str_contains($r['A'] ?? '', 'Government Medical College, Srinagar')) {
                        foreach ($jkColMap['cutoffs'] as $colLetter => $meta) {
                            $val = trim((string)($r[$colLetter] ?? ''));
                            $rank = (int)preg_replace('/[^0-9]/', '', $val);
                            if ($rank > 0 && $rank < 2500000) {
                                Cutoff::updateOrCreate(
                                    [
                                        'college_id' => $gmcSgr->college_id,
                                        'course_id'  => $courseId,
                                        'year'       => $meta['year'],
                                        'round'      => 'Final Round',
                                        'quota'      => $meta['quota'],
                                        'category'   => $meta['category'],
                                    ],
                                    [
                                        'closing_rank' => $rank,
                                    ]
                                );
                            }
                        }
                        break;
                    }
                }
            }
        }
        $this->line("  ✓ Confirmed J&K GMC Srinagar [ID {$gmcSgr->college_id}] active with cutoffs");

        $this->newLine();
        $this->info("════════════════════════════════════════════════════════════");
        $this->info("            MISSING DATA IMPORT SUMMARY                     ");
        $this->info("════════════════════════════════════════════════════════════");
        $this->table(
            ['Metric', 'Count'],
            [
                ['Colleges Matched & Updated', $stats['matched']],
                ['New Colleges Created',       $stats['created']],
                ['Colleges Re-activated',      $stats['reactivated']],
                ['State Assignments Corrected',$stats['state_fixed']],
                ['Cutoff Records Created',     $stats['cutoffs_created']],
                ['Cutoff Records Updated',     $stats['cutoffs_updated']],
            ]
        );

        return self::SUCCESS;
    }

    private function findCollege(string $rawName, int $stateId): ?College
    {
        // 1. Exact name match
        $found = $this->allCollegesCache->firstWhere('college_name', $rawName);
        if ($found) return $found;

        // 2. Normalized in same state
        $norm = $this->normalizeName($rawName);
        $found = $this->allCollegesCache->where('state_id', $stateId)->first(fn($c) => $this->normalizeName($c->college_name) === $norm);
        if ($found) return $found;

        // 3. Normalized anywhere
        $found = $this->allCollegesCache->first(fn($c) => $this->normalizeName($c->college_name) === $norm);
        if ($found) return $found;

        // 4. Token match in state
        $tokens = $this->extractDistinctiveTokens($rawName);
        if (!empty($tokens)) {
            $bestScore = 0;
            $best = null;
            foreach ($this->allCollegesCache->where('state_id', $stateId) as $c) {
                $cTokens = $this->extractDistinctiveTokens($c->college_name);
                $common = array_intersect($tokens, $cTokens);
                if (count($common) > $bestScore) {
                    $bestScore = count($common);
                    $best = $c;
                }
            }
            if ($best && $bestScore >= count($tokens) * 0.5) return $best;
        }

        // 5. Token match across all colleges (e.g. for misplaced state)
        if (!empty($tokens)) {
            $bestScore = 0;
            $best = null;
            foreach ($this->allCollegesCache as $c) {
                $cTokens = $this->extractDistinctiveTokens($c->college_name);
                $common = array_intersect($tokens, $cTokens);
                if (count($common) > $bestScore) {
                    $bestScore = count($common);
                    $best = $c;
                }
            }
            if ($best && $bestScore >= count($tokens) * 0.7) return $best;
        }

        return null;
    }

    private function mapHeaders(array $headers): array
    {
        $map = [
            'type' => null, 'state' => null, 'city' => null, 'location' => null, 'course' => null,
            'fees_display' => null, 'management_fee' => null, 'nri_fee' => null,
            'total_seats' => null, 'bed_capacity' => null, 'college_website' => null,
            'dean_email' => null, 'dean_contact' => null,
            'principal_email' => null, 'principal_contact' => null,
            'nodal_email' => null, 'nodal_contact' => null,
            'cutoffs' => []
        ];

        foreach ($headers as $colLetter => $rawH) {
            $h = strtoupper($this->cleanText($rawH));
            if (empty($h)) continue;
            if ($colLetter === 'B' || preg_match('/^TYPE$/', $h)) $map['type'] = $colLetter;
            elseif ($colLetter === 'C' || preg_match('/^STATE$/', $h)) $map['state'] = $colLetter;
            elseif ($colLetter === 'D' || preg_match('/^CITY$/', $h)) $map['city'] = $colLetter;
            elseif ($colLetter === 'E' || preg_match('/^(LOCATION|PLACE)$/', $h)) $map['location'] = $colLetter;
            elseif ($colLetter === 'F' || preg_match('/^COURSE$/', $h)) $map['course'] = $colLetter;
            elseif (preg_match('/FEES?(\s+|_)?DISPLAY/i', $h) || preg_match('/^FEE(\s+|_)?DISPLAY$/i', $h) || preg_match('/SEMI(\s+|_)?GOVT(\s+|_)?FEE/i', $h)) $map['fees_display'] = $colLetter;
            elseif (preg_match('/MANAGEMENT(\s+|_)?FEE/i', $h) || preg_match('/MANAGEMENGT(\s+|_)?FEE/i', $h)) $map['management_fee'] = $colLetter;
            elseif (preg_match('/NRI(\s+|_)?FEE/i', $h)) $map['nri_fee'] = $colLetter;
            elseif (preg_match('/TOTAL(\s+|_)?SEATS/i', $h)) $map['total_seats'] = $colLetter;
            elseif (preg_match('/BED(\s+|_)?CAPACITY/i', $h) || preg_match('/HOSPITAL(\s+|_)?BEDS/i', $h)) $map['bed_capacity'] = $colLetter;
            elseif (preg_match('/(COLLEGE(\s+|_)?WEBSITE|WEBSITE)/i', $h)) $map['college_website'] = $colLetter;
            elseif (preg_match('/DEAN(\s+|_)?EMAIL/i', $h)) $map['dean_email'] = $colLetter;
            elseif (preg_match('/DEAN(\s+|_)?(CONTACT|NUMBER|PHONE)/i', $h)) $map['dean_contact'] = $colLetter;
            elseif (preg_match('/(PRINCIPAL|PRINCIPLE)(\s+|_)?EMAIL/i', $h)) $map['principal_email'] = $colLetter;
            elseif (preg_match('/(PRINCIPAL|PRINCIPLE)(\s+|_)?(CONTACT|NUMBER|PHONE)/i', $h)) $map['principal_contact'] = $colLetter;
            elseif (preg_match('/NODAL(\s+|_)?(OFFICER(\s+|_)?|)EMAIL/i', $h)) $map['nodal_email'] = $colLetter;
            elseif (preg_match('/NODAL(\s+|_)?(OFFICER(\s+|_)?|)(CONTACT|NUMBER|PHONE)/i', $h)) $map['nodal_contact'] = $colLetter;
            elseif (preg_match('/\b(2024|2025)\b/', $h)) {
                $m = $this->parseCutoffHeader($h);
                if ($m) $map['cutoffs'][$colLetter] = $m;
            }
        }
        return $map;
    }

    private function parseCutoffHeader(string $h): ?array
    {
        $year = 2025;
        if (preg_match('/\b(2024|2025)\b/', $h, $ym)) $year = (int)$ym[1];

        $quota = 'AIQ';
        if (str_contains($h, 'MANAGEMENT') || str_contains($h, 'MGT') || str_contains($h, 'MQ') || str_contains($h, 'CAT B')) {
            $quota = 'Management';
        } elseif (str_contains($h, 'NRI')) {
            $quota = 'NRI';
        } elseif (str_contains($h, 'DEEMED')) {
            $quota = 'Deemed';
        } elseif (str_contains($h, 'MINORITY')) {
            $quota = 'Minority';
        } elseif (str_contains($h, 'AIIMS') || str_contains($h, 'CENTRAL') || str_contains($h, 'JIPMER')) {
            $quota = 'Central';
        } elseif (str_contains($h, 'STATE') || str_contains($h, 'GOVT QUOTA') || str_contains($h, 'GOVT SEAT') || str_contains($h, 'LOCAL') || str_contains($h, 'HILLY') || str_contains($h, 'DEFENCE') || str_contains($h, 'SCHOOL') || str_contains($h, 'SPORTS')) {
            $quota = 'State';
        }

        $cat = $h;
        $cat = preg_replace('/\b(2024|2025)\b/', '', $cat);
        $cat = preg_replace('/^(AIR|STATE|GOVT|QUOTA|LOCAL|SEATS|SEAT|PUNJAB|ASSAM|JHARKHAND|MEGHALAYA|TRIPURA|J&K|JIPMER|AIIMS|PONDICHERRY|HP|TN)\s+/i', '', $cat);
        $cat = preg_replace('/\b(RANK|QUOTA|SEATS|SEAT)\b/i', '', $cat);
        $cat = trim(preg_replace('/\s+/', ' ', $cat));
        if (empty($cat)) $cat = 'UR';

        if (in_array($cat, ['GENERAL', 'GEN', 'OPEN', 'UR', 'GENERAK'])) {
            $cat = 'UR';
        }

        return ['year' => $year, 'quota' => $quota, 'category' => $cat, 'header' => $h];
    }

    private function mapCollegeType(string $sheetName, string $typeVal): int
    {
        $t = strtolower(trim($typeVal));
        if (str_contains($t, 'cent')) return 3;
        if (str_contains($t, 'deem') || str_contains($sheetName, 'deemed')) return 2;
        if (str_contains($t, 'priv') || str_contains($sheetName, '_pvt')) return 1;
        if (str_contains($t, 'gov') || str_contains($sheetName, '_govt')) return 0;
        return 1;
    }

    private function normalizeName(string $name): string
    {
        $str = $this->cleanText($name);
        $str = preg_replace('/\([^)]*\)/', '', $str);
        $str = preg_replace('/[^a-zA-Z0-9]/', ' ', strtolower($str));
        $str = str_replace(['collge', 'collegle', 'govt', 'instt', 'inst', 'medicalcollege'], ['college', 'college', 'government', 'institute', 'institute', 'medical college'], $str);
        return trim(preg_replace('/\s+/', ' ', $str));
    }

    private function extractDistinctiveTokens(string $name): array
    {
        $stop = ['government', 'govt', 'medical', 'college', 'hospital', 'institute', 'inst', 'sciences', 'science', 'research', 'centre', 'center', 'and', 'of', 'society', 'trust', 'memorial', 'general', 'super', 'specialty', 'speciality', 'district', 'the', 'taluk', 'mandal', 'deemed', 'university', 'pvt', 'private'];
        $cleaned = strtolower(preg_replace('/[^a-zA-Z0-9]/', ' ', $name));
        $tokens = array_filter(explode(' ', $cleaned));
        $filtered = [];
        foreach ($tokens as $t) {
            if (strlen($t) > 2 && !in_array($t, $stop)) $filtered[] = $t;
        }
        return array_values($filtered);
    }

    private function cleanText(?string $str): string
    {
        if (!$str) return '';
        $str = str_replace(["\xc2\xa0", "\xa0"], ' ', $str);
        return trim(preg_replace('/\s+/', ' ', $str));
    }

    private function extractEmail(?string $str): ?string
    {
        if (!$str) return null;
        if (preg_match('/[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}/', $str, $m)) return $m[0];
        return null;
    }

    private function cleanContact(?string $str): ?string
    {
        if (!$str) return null;
        $cleaned = trim(str_replace(["\r", "\n"], ', ', $str));
        return substr($cleaned, 0, 255);
    }
}
