<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\College;
use App\Models\Cutoff;
use App\Models\SeatMatrix;
use App\Models\State;
use App\Models\Course;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;

class UpdateClientMissingData extends Command
{
    protected $signature = 'import:missing-data {--file= : Path to extracted_missing_sheets.json}';
    protected $description = 'Consolidate duplicates, fix typos, map officer names, import reviewed missing college data and cutoffs';

    private $stateCache = [];
    private $allCollegesCache;

    public function handle(): int
    {
        // 1. Ensure migrations are up to date (e.g. dean_name, principal_name, nodal_name)
        $this->info("Checking database migrations...");
        Artisan::call('migrate', ['--force' => true]);

        // 2. Consolidate duplicates, resolve Kerala typos, rescue images, release old slugs
        $this->info("Consolidating duplicates and resolving spelling conflicts...");
        $this->consolidateDuplicates();

        // 3. Load JSON data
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
        // Refresh all colleges cache after consolidation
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
            'kerala' => 'Kerala',
            'tamil_nadu' => 'Tamil Nadu',
            'karnataka' => 'Karnataka',
            'andra_pradesh' => 'Andhra Pradesh',
            'telangana' => 'Telangana',
            'uttarakhand' => 'Uttarakhand',
            'bihar' => 'Bihar',
            'jharkhand' => 'Jharkhand',
            'gujarath' => 'Gujarat',
            'meghalaya' => 'Meghalaya',
            'arunachal_pradesh' => 'Arunachal Pradesh',
            'chandigrah' => 'Chandigarh',
            'delhi' => 'Delhi',
            'tripura' => 'Tripura',
            'rajasthan' => 'Rajasthan',
            'haryana' => 'Haryana',
            'chhattisgarh' => 'Chhattisgarh',
            'chattisgrah' => 'Chhattisgarh',
            'himachal_pradesh' => 'Himachal',
            'odissa' => 'Odisha',
            'madhya_pradesh' => 'Madhya Pradesh',
            'maharastra' => 'Maharashtra',
            'sikkim' => 'Sikkim',
            'goa' => 'Goa',
            'manipur' => 'Manipur',
            'uttarpradesh' => 'Uttar Pradesh',
            'jammu_kashmir' => 'Jammu & Kashmir',
            'punjab' => 'Punjab',
            'mizoram' => 'Mizoram',
            'west_bengal' => 'West Bengal',
            'assam' => 'Assam',
            'puducherry' => 'Pondicherry',
            'nagaland' => 'Nagaland',
            'andaman_nicobar' => 'Andaman & Nicobar',
            'dadra_nagar_haveli' => 'Dadra & Nagar Haveli',
        ];

        foreach ($sheetsData as $sheetName => $rows) {
            if (count($rows) < 2)
                continue;

            $stateName = 'Kerala';
            $stateId = 1;
            foreach ($mapping as $k => $v) {
                if (str_starts_with($sheetName, $k)) {
                    $stateName = $v;
                    $st = $this->stateCache->get(strtolower($v));
                    if ($st)
                        $stateId = $st->id;
                    break;
                }
            }

            $this->line("────────────────────────────────────────────────────────────");
            $this->info("Processing sheet: {$sheetName} (Target State: {$stateName} [ID {$stateId}])");

            $headers = $rows[0];
            $colMap = $this->mapHeaders($headers);

            foreach (array_slice($rows, 1) as $row) {
                $rawName = $this->cleanText($row['A'] ?? '');
                if (!$rawName)
                    continue;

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
                $seats = (int) preg_replace('/[^0-9]/', '', (string) ($row[$colMap['total_seats'] ?? ''] ?? ''));
                $beds = (int) preg_replace('/[^0-9]/', '', (string) ($row[$colMap['bed_capacity'] ?? ''] ?? ''));
                $website = $this->cleanText($row[$colMap['college_website'] ?? ''] ?? '');
                $deanName = $this->cleanText($row[$colMap['dean_name'] ?? ''] ?? '');
                $deanEmail = $this->extractEmail($row[$colMap['dean_email'] ?? ''] ?? '');
                $deanContact = $this->cleanContact($row[$colMap['dean_contact'] ?? ''] ?? '');
                $principalName = $this->cleanText($row[$colMap['principal_name'] ?? ''] ?? '');
                $principalEmail = $this->extractEmail($row[$colMap['principal_email'] ?? ''] ?? '');
                $principalContact = $this->cleanContact($row[$colMap['principal_contact'] ?? ''] ?? '');
                $nodalName = $this->cleanText($row[$colMap['nodal_name'] ?? ''] ?? '');
                $nodalEmail = $this->extractEmail($row[$colMap['nodal_email'] ?? ''] ?? '');
                $nodalContact = $this->cleanContact($row[$colMap['nodal_contact'] ?? ''] ?? '');

                // AIQ summary ranks
                $genRank = null;
                $obcRank = null;
                $scRank = null;
                $stRank = null;
                foreach ($colMap['cutoffs'] as $colLetter => $meta) {
                    if ($meta['year'] === 2025 && $meta['quota'] === 'AIQ') {
                        $val = (int) preg_replace('/[^0-9]/', '', (string) ($row[$colLetter] ?? ''));
                        if ($val > 0) {
                            if ($meta['category'] === 'UR' && !$genRank)
                                $genRank = $val;
                            if ($meta['category'] === 'OBC' && !$obcRank)
                                $obcRank = $val;
                            if ($meta['category'] === 'SC' && !$scRank)
                                $scRank = $val;
                            if ($meta['category'] === 'ST' && !$stRank)
                                $stRank = $val;
                        }
                    }
                }

                $updateData = [
                    'state_id' => $stateId,
                    'college_type' => $targetType,
                    'courses' => 'MBBS',
                    'cutoff_year' => '2025',
                    'is_active' => 1, // ALWAYS ACTIVE
                ];
                if ($city)
                    $updateData['city'] = $city;
                if ($place)
                    $updateData['place'] = $place;
                if ($stateVal)
                    $updateData['state'] = $stateVal;
                if ($fees)
                    $updateData['college_fees'] = $fees;
                if ($mgmtFee)
                    $updateData['management_fee'] = $mgmtFee;
                if ($nriFee)
                    $updateData['nri_fee'] = $nriFee;
                if ($seats > 0)
                    $updateData['total_seats'] = $seats;
                if ($beds > 0)
                    $updateData['hospital_beds'] = $beds;
                if ($website)
                    $updateData['website_link'] = $website;
                if ($deanName)
                    $updateData['dean_name'] = $deanName;
                if ($deanEmail)
                    $updateData['dean_email'] = $deanEmail;
                if ($deanContact)
                    $updateData['dean_contact'] = $deanContact;
                if ($principalName)
                    $updateData['principal_name'] = $principalName;
                if ($principalEmail)
                    $updateData['principal_email'] = $principalEmail;
                if ($principalContact)
                    $updateData['principal_contact'] = $principalContact;
                if ($nodalName)
                    $updateData['nodal_name'] = $nodalName;
                if ($nodalEmail)
                    $updateData['nodal_email'] = $nodalEmail;
                if ($nodalContact)
                    $updateData['nodal_contact'] = $nodalContact;
                if ($genRank)
                    $updateData['general_rank'] = $genRank;
                if ($obcRank)
                    $updateData['obc_rank'] = $obcRank;
                if ($scRank)
                    $updateData['sc_rank'] = $scRank;
                if ($stRank)
                    $updateData['st_rank'] = $stRank;

                if ($college) {
                    $stats['matched']++;
                    if ($college->is_active == 0)
                        $stats['reactivated']++;
                    if ($college->state_id != $stateId)
                        $stats['state_fixed']++;

                    College::withoutEvents(function () use ($college, $updateData) {
                        $college->update($updateData);
                    });
                    $this->line("  ✓ Matched & Activated: [ID {$college->college_id}] {$college->college_name}");
                } else {
                    $stats['created']++;
                    $updateData['college_name'] = $rawName;
                    $updateData['slug'] = Str::slug($rawName);
                    // Ensure unique slug
                    $baseSlug = $updateData['slug'];
                    $slugCounter = 1;
                    while (College::where('slug', $updateData['slug'])->exists()) {
                        $updateData['slug'] = $baseSlug . '-' . $slugCounter++;
                    }
                    $college = College::withoutEvents(function () use ($updateData) {
                        return College::create($updateData);
                    });
                    $this->allCollegesCache->push($college);
                    $this->line("  + Created New: [ID {$college->college_id}] {$college->college_name}");
                }

                // Process Cutoffs
                $catCutoffs = [];
                foreach ($colMap['cutoffs'] as $colLetter => $meta) {
                    $val = trim((string) ($row[$colLetter] ?? ''));
                    $rank = (int) preg_replace('/[^0-9]/', '', $val);
                    if ($rank > 0 && $rank < 2500000) {
                        if ($meta['year'] === 2025) {
                            $catCutoffs[$meta['category']] = $rank;
                        }
                        $cutoffRec = Cutoff::updateOrCreate(
                            [
                                'college_id' => $college->college_id,
                                'course_id' => $courseId,
                                'year' => $meta['year'],
                                'round' => 'Final Round',
                                'quota' => $meta['quota'],
                                'category' => $meta['category'],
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
                    College::withoutEvents(function () use ($college, $catCutoffs) {
                        $cur = $college->category_cutoffs ?: [];
                        $college->update(['category_cutoffs' => array_merge($cur, $catCutoffs)]);
                    });
                }

                if ($seats > 0) {
                    SeatMatrix::updateOrCreate(
                        [
                            'college_id' => $college->college_id,
                            'course_id' => $courseId,
                            'category' => 'UR',
                            'quota' => 'AIQ',
                        ],
                        [
                            'total_seats' => $seats,
                        ]
                    );
                }
            }
        }

        // 4. Ensure specific reviewed colleges have full canonical attributes
        $this->verifyReviewedColleges($courseId);

        $this->newLine();
        $this->info("════════════════════════════════════════════════════════════");
        $this->info("            DATA IMPORT & CONSOLIDATION SUMMARY             ");
        $this->info("════════════════════════════════════════════════════════════");
        $this->table(
            ['Metric', 'Count'],
            [
                ['Colleges Matched & Updated', $stats['matched']],
                ['New Colleges Created', $stats['created']],
                ['Colleges Re-activated', $stats['reactivated']],
                ['State Assignments Corrected', $stats['state_fixed']],
                ['Cutoff Records Created', $stats['cutoffs_created']],
                ['Cutoff Records Updated', $stats['cutoffs_updated']],
            ]
        );

        return self::SUCCESS;
    }

    /**
     * Consolidate duplicate colleges, rescue physical images, and release slugs safely.
     */
    protected function consolidateDuplicates(): void
    {
        // Helper merge closure
        $mergePair = function (int $keepId, int $removeId, string $correctName, string $correctSlug, array $extra = []) {
            $target = College::find($keepId);
            $old = College::find($removeId);

            if (!$target)
                return;

            if ($old) {
                // 1. Rescue image / banner if target lacks one
                if ($old->college_image && (!$target->college_image || str_contains($target->college_image, 'default'))) {
                    $target->college_image = $old->college_image;
                }
                if ($old->college_banner && (!$target->college_banner || str_contains($target->college_banner, 'default'))) {
                    $target->college_banner = $old->college_banner;
                }
                foreach (['extra_image_1', 'extra_image_2', 'extra_image_3'] as $imgField) {
                    if ($old->$imgField && !$target->$imgField) {
                        $target->$imgField = $old->$imgField;
                    }
                }

                // 2. Repoint cutoffs, seat matrices, choices
                Cutoff::where('college_id', $old->college_id)->update(['college_id' => $target->college_id]);
                SeatMatrix::where('college_id', $old->college_id)->update(['college_id' => $target->college_id]);
                DB::table('choices')->where('college_id', $old->college_id)->update(['college_id' => $target->college_id]);

                // 3. Release old slug to avoid unique constraint collisions
                $old->slug = 'merged-old-' . $old->college_id . '-' . substr(md5(uniqid()), 0, 6);
                $old->is_active = 0;
                $old->college_name = $old->college_name . ' [MERGED INTO ID ' . $target->college_id . ']';
                $old->save();
            }

            // 4. Update target college
            $target->fill(array_merge([
                'college_name' => $correctName,
                'slug' => $correctSlug,
                'is_active' => 1,
            ], $extra));
            $target->save();

            $this->line("  ✓ Merged & Consolidated: [ID {$target->college_id}] {$target->college_name}");
        };

        // 1. Kottayam: ID 122 (has 89 cutoffs) <- ID 15 (has image)
        $mergePair(122, 15, 'Government Medical College, Kottayam', 'government-medical-college-kottayam', [
            'city' => 'Kottayam',
            'place' => 'Arpookara, Kottayam'
        ]);

        // 2. Ernakulam / Kochi: ID 121 (has 81 cutoffs) <- ID 13 (has image)
        $mergePair(121, 13, 'Government Medical College, Ernakulam', 'government-medical-college-ernakulam', [
            'city' => 'Ernakulam',
            'place' => 'HMT Colony, Kalamassery, Kochi'
        ]);

        // 3. Thiruvananthapuram: ID 131 (has 51 cutoffs) <- ID 7, 12, 115 (have images)
        $tvmTarget = College::find(131);
        if ($tvmTarget) {
            $c7 = College::find(7);
            if ($c7 && $c7->college_image && (!$tvmTarget->college_image || str_contains($tvmTarget->college_image, 'default'))) {
                $tvmTarget->college_image = $c7->college_image;
                $tvmTarget->college_banner = $c7->college_banner;
            }
            foreach ([7, 12, 115] as $dupId) {
                $dup = College::find($dupId);
                if ($dup) {
                    Cutoff::where('college_id', $dup->college_id)->update(['college_id' => $tvmTarget->college_id]);
                    SeatMatrix::where('college_id', $dup->college_id)->update(['college_id' => $tvmTarget->college_id]);
                    DB::table('choices')->where('college_id', $dup->college_id)->update(['college_id' => $tvmTarget->college_id]);
                    $dup->slug = 'merged-old-' . $dup->college_id . '-' . substr(md5(uniqid()), 0, 6);
                    $dup->is_active = 0;
                    $dup->college_name = $dup->college_name . ' [MERGED INTO ID 131]';
                    $dup->save();
                }
            }
            $tvmTarget->fill([
                'college_name' => 'Government Medical College, Thiruvananthapuram',
                'slug' => 'government-medical-college-thiruvananthapuram',
                'city' => 'Thiruvananthapuram',
                'place' => 'Medical College P.O., Thiruvananthapuram',
                'is_active' => 1,
            ]);
            $tvmTarget->save();
            $this->line("  ✓ Merged & Consolidated: [ID 131] Government Medical College, Thiruvananthapuram");
        }

        // 4. Pathanamthitta: ID 128 <- ID 20
        $mergePair(128, 20, 'Government Medical College, Konni, Pathanamthitta', 'government-medical-college-konni-pathanamthitta', [
            'city' => 'Pathanamthitta',
            'place' => 'Konni, Pathanamthitta'
        ]);

        // 5. Alappuzha: ID 132 <- ID 23
        $mergePair(132, 23, 'Govt. T.D. Medical College, Alappuzha', 'govt-td-medical-college-alappuzha', [
            'city' => 'Alappuzha',
            'place' => 'Vandanam, Alappuzha'
        ]);

        // 6. Kollam: ID 125 <- ID 105
        $mergePair(125, 105, 'Government Medical College, Parippally, Kollam', 'government-medical-college-parippally-kollam', [
            'city' => 'Kollam',
            'place' => 'Parippally, Kollam'
        ]);

        // 7. Wayanad: ID 130 <- ID 104
        $mergePair(130, 104, 'Government Medical College, Wayanad', 'government-medical-college-wayanad', [
            'city' => 'Wayanad',
            'place' => 'Mananthavady, Wayanad'
        ]);

        // 8. Kasaragod: ID 129 <- ID 108
        $mergePair(129, 108, 'Government Medical College, Kasaragod', 'government-medical-college-kasaragod', [
            'city' => 'Kasaragod',
            'place' => 'Ukkinadka, Badiadka, Kasaragod'
        ]);

        // 9. Kozhikode: ID 123 <- ID 8, 14
        $mergePair(123, 8, 'Government Medical College, Kozhikode', 'government-medical-college-kozhikode', [
            'city' => 'Kozhikode',
            'place' => 'Medical College P.O., Kozhikode'
        ]);
        $c14 = College::find(14);
        if ($c14) {
            $c14->slug = 'merged-old-14-' . substr(md5(uniqid()), 0, 6);
            $c14->is_active = 0;
            $c14->save();
        }

        // 10. Manjeri: ID 124 <- ID 21
        $mergePair(124, 21, 'Government Medical College, Manjeri, Malappuram', 'government-medical-college-manjeri-malappuram', [
            'city' => 'Malappuram',
            'place' => 'Manjeri, Malappuram'
        ]);

        // 11. Kannur: ID 127 <- ID 9
        $mergePair(127, 9, 'Government Medical College, Kannur', 'government-medical-college-kannur', [
            'city' => 'Kannur',
            'place' => 'Pariyaram, Kannur'
        ]);

        // 12. Palakkad, Idukki, Thrissur clean
        $c107 = College::find(107);
        if ($c107) {
            $c107->update([
                'college_name' => 'Government Medical College, Palakkad',
                'slug' => 'government-medical-college-palakkad',
                'city' => 'Palakkad',
                'place' => 'Kanjikode, Palakkad',
                'is_active' => 1,
            ]);
        }
        $c103 = College::find(103);
        if ($c103) {
            $c103->update([
                'college_name' => 'Government Medical College, Idukki',
                'slug' => 'government-medical-college-idukki',
                'city' => 'Idukki',
                'place' => 'Painavu, Idukki',
                'is_active' => 1,
            ]);
        }
        $c106 = College::find(106);
        if ($c106) {
            $c106->update([
                'college_name' => 'Government Medical College, Thrissur',
                'slug' => 'government-medical-college-thrissur',
                'city' => 'Thrissur',
                'place' => 'Medical College P.O., Thrissur',
                'is_active' => 1,
            ]);
        }

        // 13. Kerala Private duplicates
        $deactivate = function ($id, $reason = 'Inactive') {
            $c = College::find($id);
            if ($c) {
                $c->slug = 'deact-old-' . $c->college_id . '-' . substr(md5(uniqid()), 0, 6);
                $c->is_active = 0;
                $c->college_name = $c->college_name . " [$reason]";
                $c->save();
            }
        };

        $mergePair(141, 4, 'MES Medical College, Perinthalmanna, Malappuram', 'mes-medical-college-perinthalmanna-malappuram');
        $c22 = College::find(22);
        if ($c22) {
            $c22->slug = 'merged-old-22-' . substr(md5(uniqid()), 0, 6);
            $c22->is_active = 0;
            $c22->save();
        }
        $mergePair(138, 18, 'Azeezia Institute of Medical Sciences, Meyyannoor, Kollam', 'azeezia-institute-of-medical-sciences-meyyannoor-kollam');
        $mergePair(138, 75, 'Azeezia Institute of Medical Sciences, Meyyannoor, Kollam', 'azeezia-institute-of-medical-sciences-meyyannoor-kollam');
        $mergePair(134, 95, 'Believers Church Medical College Hospital, Thiruvalla', 'believers-church-medical-college-hospital-thiruvalla');
        $mergePair(150, 1, 'Dr. Somervell Memorial CSI Medical College, Karakonam (SMC)', 'dr-somervell-memorial-csi-medical-college-karakonam-smc');

        // Kerala Al-Azhar & Amrita
        $mergePair(152, 16, 'Al Azhar Medical College, Thodupuzha (AAM)', 'al-azhar-medical-college-thodupuzha-aam', ['city' => 'Thodupuzha', 'place' => 'Perumpillichira, Thodupuzha']);
        $deactivate(73, 'Dental College');
        $mergePair(153, 89, 'Amrita Institute of Medical Sciences (Amrita Hospital), Kochi', 'amrita-institute-of-medical-sciences-kochi', ['city' => 'Kochi', 'place' => 'Ponekkara, Edappally, Kochi']);
        $deactivate(118, 'Old test entry');
        $deactivate(10, 'Dental College');
        $deactivate(71, 'Dental College');

        // Kerala Other Private Duplicates & Rescue Images
        $mergePair(135, 3, 'Jubilee Mission Medical College & Research Institute, Thrissur (JMC)', 'jubilee-mission-medical-college-research-institute-thrissur-jmc');
        $mergePair(144, 5, 'Pushpagiri Institute of Medical Sciences and Research Centre, Tiruvalla (PIM)', 'pushpagiri-institute-of-medical-sciences-and-research-centre-tiruvalla-pim');
        $mergePair(146, 6, 'Sree Gokulam Medical College & Research Foundation, Venjaramoodu, Trivandrum (SGC)', 'sree-gokulam-medical-college-research-foundation-venjaramoodu-trivandrum-sgc');
        $mergePair(151, 19, "Dr. Moopen's Medical College, Meppadi, Wayanad (DMM)", 'dr-moopens-medical-college-meppadi-wayanad-dmm');
        $mergePair(137, 92, 'Travancore Medical College, Umayanalloor, Kollam (TRA)', 'travancore-medical-college-umayanalloor-kollam-tra');
        $deactivate(97, 'Duplicate Travancore');
        $mergePair(139, 98, 'Malabar Medical College Hospital & Research Centre, Modakkallur, Kozhikode (MMC)', 'malabar-medical-college-hospital-research-centre-modakkallur-kozhikode-mmc');
        $mergePair(143, 99, 'Mount Zion Medical College, Chayalode, Ezhamkulam, Adoor, Pathanamthitta (MZM)', 'mount-zion-medical-college-chayalode-ezhamkulam-adoor-pathanamthitta-mzm');
        $mergePair(145, 88, 'Sree Uthradom Thirunal Academy of Medical Sciences, Vencode, Vattappara, Thiruvananthapuram (SUT)', 'sree-uthradom-thirunal-academy-of-medical-sciences-vattappara-sut');
        $deactivate(100, 'Duplicate SUT');
        $mergePair(147, 101, 'Sree Narayana Institute of Medical Sciences, Chalakka, Ernakulam. (SIM)', 'sree-narayana-institute-of-medical-sciences-chalakka-ernakulam-sim');

        // Deactivate remaining Kerala Dental Colleges
        foreach ([72, 76, 77, 79, 80, 81, 84, 86, 90, 91, 93] as $did) {
            $deactivate($did, 'Dental College');
        }

        // 14. Tamil Nadu Duplicates & Rescue Images
        $mergePair(859, 112, 'Arunai Medical College and Hospital, Mathur Tiruvannamalai', 'arunai-medical-college-mathur-tiruvannamalai');
        $mergePair(860, 114, 'Indira Medical College & Hospitals, Thiruvallur', 'indira-medical-college-thiruvallur');
        $mergePair(863, 262, 'Madha Medical College and Hospital, Thandalam, Chennai', 'madha-medical-college-thandalam-chennai');
        $mergePair(885, 264, 'Panimalar Medical College Hospital & Research Institute, Chennai (Christian Minority)', 'panimalar-medical-college-hospital-research-institute-chennai');
        $mergePair(864, 265, 'PSP Medical College Hospital and Research Institute, T.Nagar, Chennai', 'psp-medical-college-hospital-research-institute-chennai');
        $mergePair(865, 269, 'Srinivasan Medical College and Hospital, Samayapuram Tiruchirappalli', 'srinivasan-medical-college-samayapuram-tiruchirappalli');
        $mergePair(866, 270, 'St. Peters Medical College, Hospital and Research Institute, Hosur, Krishnagiri', 'st-peters-medical-college-hospital-research-institute-hosur');
        $mergePair(867, 271, 'Swamy Vivekananda Medical College Hospital and Research Institute,Tiruchengode, Namakkal', 'swamy-vivekanandha-medical-college-hospital-namakkal');
        $mergePair(862, 49, 'KMCH Institute of Health sciences & Research, Coimbatore', 'kmch-institute-of-health-sciences-research-coimbatore');
        $mergePair(57, 272, 'Tagore Medical College & Hospital, Chennai', 'tagore-medical-college-hospital-chennai');
        $mergePair(869, 56, 'Trichy SRM Medical College Hospital & Research Centre, Trichy (Telugu Linguistic Minority)', 'trichy-srm-medical-college-hospital-research-centre-trichy');
        $mergePair(109, 259, 'Melmaruvathur Adhiparasakthi Institute of Medical Science and Research, Melmaruvathur', 'melmaruvathur-adhiparasakthi-institute-of-medical-sciences-melmaruvathur');
        $deactivate(51, 'Pondicherry College');
        $deactivate(70, 'Dental College');
        $deactivate(279, 'VELS Dummy');

        // 15. Chhattisgarh Duplicates & Rescue Images
        $mergePair(886, 496, 'Bharat Ratna Late Shri Atal Bihari Vajpayee Memorial Government Medical College, Rajnandgaon', 'bharat-ratna-late-shri-atal-bihari-vajpayee-memorial-gmc-rajnandgaon', ['city' => 'Rajnandgaon']);
        $mergePair(887, 501, 'Shrimati Indira Gandhi Memorial Government Medical College, Kanker', 'shrimati-indira-gandhi-memorial-government-medical-college-kanker', ['city' => 'Kanker']);

        // 16. Himachal Pradesh Duplicates & Rescue Images
        $mergePair(874, 731, 'Dr. Yashwant Singh Parmar Government Medical College, Nahan', 'dr-yashwant-singh-parmar-government-medical-college-nahan', ['city' => 'Nahan', 'place' => 'Nahan, Sirmour']);

        // 17. Odisha Duplicates & Rescue Images
        $mergePair(875, 644, 'Maharaja Jajati Keshari Medical College and Hospital, Jajpur', 'maharaja-jajati-keshari-medical-college-hospital-jajpur', ['city' => 'Jajpur']);

        // 18. Maharashtra Duplicates & Rescue Images
        $mergePair(879, 530, 'Government Medical College and Maharashtra Post Graduate Institute of Education and Research, Nashik', 'gmc-post-graduate-institute-nashik', ['city' => 'Nashik']);

        // 19. Uttar Pradesh Duplicates & Rescue Images
        $mergePair(882, 378, 'Dr. Bhimrao Ramji Ambedkar Government Medical College, Kannauj', 'dr-bhimrao-ramji-ambedkar-government-medical-college-kannauj', ['city' => 'Kannauj']);

        // 20. Punjab Duplicates & Rescue Images
        $mergePair(881, 715, 'RIMT Medical College and Hospital, Mandi Gobindgarh, Punjab', 'rimt-medical-college-and-hospital-mandi-gobindgarh-punjab', ['city' => 'Mandi Gobindgarh']);

        // 21. Karnataka Cleanups
        $deactivate(173, 'KEA Test Entry');
        $jjm = College::find(199);
        if ($jjm) {
            $jjm->update([
                'college_name' => 'JJM Medical College, Davangere',
                'slug' => 'jjm-medical-college-davangere',
                'city' => 'Davangere',
                'place' => 'Davangere, Karnataka'
            ]);
        }

        // 22. Andhra Pradesh Cleanups (Exclude old scraped GMC Machilipatnam not in client Excel)
        $deactivate(287, 'Old test entry not in client Excel');

        // 23. Haryana Duplicate
        $mergePair(636, 640, 'Maharishi Markandeshwar College Of Medical Sciences & Research- Sadopur', 'maharishi-markandeshwar-college-of-medical-sciences-research-sadopur');
    }

    /**
     * Verify reviewed colleges (Jagannath Gupta Kolkata & Santhosh Medical Ghaziabad)
     */
    protected function verifyReviewedColleges(int $courseId): void
    {
        $this->info("Verifying West Bengal Private: Jagannath Gupta Institute, Kolkata...");
        $jimsh = College::where('college_name', 'LIKE', '%Jagannath Gupta Institute of Medical Sciences & Hospital, Kolkata%')
            ->where('college_name', 'NOT LIKE', '%North%')
            ->first();

        if (!$jimsh) {
            $jimsh = College::create([
                'college_name' => 'Jagannath Gupta Institute of Medical Sciences & Hospital, Kolkata',
                'slug' => 'jagannath-gupta-institute-of-medical-sciences-hospital-kolkata',
                'state_id' => 43, // West Bengal
                'college_type' => 1,  // Private
                'city' => 'Budge Budge',
                'place' => 'Kolkata, West Bengal',
                'courses' => 'MBBS',
                'college_fees' => '₹5,48,000*',
                'management_fee' => '₹21,88,000*',
                'nri_fee' => '₹26,66,666*',
                'total_seats' => 200,
                'hospital_beds' => 950,
                'website_link' => 'http://www.jimsh.org/',
                'dean_name' => 'Dr. Dipankar Bhattacharya',
                'dean_email' => 'principal@jimsh.org',
                'dean_contact' => '03324820676, 03324823500, 9432287171',
                'principal_name' => 'Prof Dr. Dipankar Bhattacharyya',
                'principal_email' => 'principal@jimsh.org',
                'principal_contact' => '9432287171, 03324823500, 03324820676',
                'cutoff_year' => '2025',
                'is_active' => 1,
            ]);
        } else {
            $jimsh->update([
                'college_name' => 'Jagannath Gupta Institute of Medical Sciences & Hospital, Kolkata',
                'slug' => 'jagannath-gupta-institute-of-medical-sciences-hospital-kolkata',
                'state_id' => 43,
                'college_type' => 1,
                'city' => 'Budge Budge',
                'place' => 'Kolkata, West Bengal',
                'college_fees' => '₹5,48,000*',
                'management_fee' => '₹21,88,000*',
                'nri_fee' => '₹26,66,666*',
                'total_seats' => 200,
                'hospital_beds' => 950,
                'website_link' => 'http://www.jimsh.org/',
                'dean_name' => 'Dr. Dipankar Bhattacharya',
                'dean_email' => 'principal@jimsh.org',
                'dean_contact' => '03324820676, 03324823500, 9432287171',
                'principal_name' => 'Prof Dr. Dipankar Bhattacharyya',
                'principal_email' => 'principal@jimsh.org',
                'principal_contact' => '9432287171, 03324823500, 03324820676',
                'is_active' => 1,
            ]);
        }

        // Cutoffs for Jagannath Gupta Kolkata
        $wbCutoffs = [
            ['quota' => 'State', 'category' => 'UR', 'year' => 2025, 'rank' => 84027],
            ['quota' => 'State', 'category' => 'UR', 'year' => 2024, 'rank' => 59372],
            ['quota' => 'State', 'category' => 'ST', 'year' => 2025, 'rank' => 868487],
            ['quota' => 'State', 'category' => 'ST', 'year' => 2024, 'rank' => 703663],
            ['quota' => 'State', 'category' => 'SC', 'year' => 2025, 'rank' => 176511],
            ['quota' => 'State', 'category' => 'SC', 'year' => 2024, 'rank' => 242743],
            ['quota' => 'State', 'category' => 'EWS', 'year' => 2025, 'rank' => 131463],
            ['quota' => 'State', 'category' => 'EWS', 'year' => 2024, 'rank' => 111276],
            ['quota' => 'State', 'category' => 'OBC_A', 'year' => 2025, 'rank' => 66011],
            ['quota' => 'State', 'category' => 'OBC_A', 'year' => 2024, 'rank' => 45961],
            ['quota' => 'State', 'category' => 'OBC_B', 'year' => 2025, 'rank' => 73599],
            ['quota' => 'State', 'category' => 'OBC_B', 'year' => 2024, 'rank' => 57190],
            ['quota' => 'Management', 'category' => 'MANAGEMENT', 'year' => 2025, 'rank' => 491918],
            ['quota' => 'Management', 'category' => 'MANAGEMENT', 'year' => 2024, 'rank' => 253911],
            ['quota' => 'Management', 'category' => 'UR', 'year' => 2025, 'rank' => 944312],
            ['quota' => 'NRI', 'category' => 'NRI', 'year' => 2025, 'rank' => 1195103],
            ['quota' => 'NRI', 'category' => 'NRI', 'year' => 2024, 'rank' => 1286978],
        ];
        foreach ($wbCutoffs as $cut) {
            Cutoff::updateOrCreate(
                [
                    'college_id' => $jimsh->college_id,
                    'course_id' => $courseId,
                    'year' => $cut['year'],
                    'round' => 'Final Round',
                    'quota' => $cut['quota'],
                    'category' => $cut['category'],
                ],
                ['closing_rank' => $cut['rank']]
            );
        }
        SeatMatrix::updateOrCreate(
            ['college_id' => $jimsh->college_id, 'course_id' => $courseId, 'category' => 'UR', 'quota' => 'AIQ'],
            ['total_seats' => 200]
        );
        $this->line("  ✓ Confirmed Jagannath Gupta Kolkata [ID {$jimsh->college_id}] active with cutoffs, contacts, 200 seats.");

        // West Bengal Private: Jagannath Gupta North Kolkata
        $jNorth = College::where('college_name', 'LIKE', '%Jagannath Gupta%')
            ->where('college_name', 'LIKE', '%North%')
            ->first();
        if ($jNorth) {
            $jNorth->update([
                'college_name' => 'Jagannath Gupta Institute of Medical Sciences & Hospital, North Kolkata',
                'place' => 'North Kolkata, West Bengal',
                'city' => 'North Kolkata',
                'state' => 'West Bengal',
                'is_active' => 1,
            ]);
            $this->line("  ✓ Confirmed Jagannath Gupta North Kolkata [ID {$jNorth->college_id}] active with distinct city and location.");
        }

        // Uttar Pradesh Deemed: Santhosh Medical College
        $this->info("Verifying UP Deemed: Santhosh Medical College, Ghaziabad...");
        $santosh = College::where('college_name', 'LIKE', '%Santhosh Medical College%')
            ->orWhere('college_name', 'LIKE', '%Santosh Medical College%')
            ->first();

        if ($santosh) {
            $santosh->update([
                'college_name' => 'Santhosh Medical College, Ghaziabad (DEEMED)',
                'slug' => 'santhosh-medical-college-ghaziabad-deemed',
                'state_id' => 20, // Uttar Pradesh
                'college_type' => 2,  // Deemed
                'city' => 'Ghaziabad',
                'courses' => 'MBBS',
                'management_fee' => '₹24,00,000*',
                'nri_fee' => '₹43,00,000*',
                'total_seats' => 150,
                'hospital_beds' => 800,
                'website_link' => 'https://www.santosh.ac.in/',
                'dean_name' => 'Dr Alka Agarwal',
                'dean_email' => 'dean.smc@santosh.ac.in',
                'dean_contact' => '120-2741777, 9818202567',
                'principal_email' => 'santosh@satoshuniversity.com',
                'principal_contact' => '0120-4933350, 7838554404',
                'nodal_name' => 'Dr V P Gupta',
                'nodal_email' => 'registrar@santosh.ac.in',
                'nodal_contact' => '7838888790',
                'cutoff_year' => '2025',
                'is_active' => 1,
            ]);

            $santoshCutoffs = [
                ['quota' => 'NRI', 'category' => 'NRI PRIORITY I', 'year' => 2025, 'rank' => 1013739],
                ['quota' => 'NRI', 'category' => 'NRI PRIORITY II', 'year' => 2025, 'rank' => 1101947],
                ['quota' => 'NRI', 'category' => 'OPEN', 'year' => 2024, 'rank' => 650209],
                ['quota' => 'Deemed', 'category' => 'OPEN', 'year' => 2025, 'rank' => 632652],
                ['quota' => 'Deemed', 'category' => 'OPEN', 'year' => 2024, 'rank' => 469160],
            ];
            foreach ($santoshCutoffs as $cut) {
                Cutoff::updateOrCreate(
                    [
                        'college_id' => $santosh->college_id,
                        'course_id' => $courseId,
                        'year' => $cut['year'],
                        'round' => 'Final Round',
                        'quota' => $cut['quota'],
                        'category' => $cut['category'],
                    ],
                    ['closing_rank' => $cut['rank']]
                );
            }
            SeatMatrix::updateOrCreate(
                ['college_id' => $santosh->college_id, 'course_id' => $courseId, 'category' => 'UR', 'quota' => 'AIQ'],
                ['total_seats' => 150]
            );
            $this->line("  ✓ Confirmed Santhosh Medical College [ID {$santosh->college_id}] active with cutoffs, contacts, 150 seats.");
        }

        // J&K Srinagar
        $gmcSgr = College::where('college_name', 'LIKE', '%Government Medical College, Srinagar%')->first();
        if ($gmcSgr) {
            $gmcSgr->update(['is_active' => 1, 'state_id' => 34, 'college_type' => 0]);
        }

        // Clean city/place for canonical Kerala Govt Colleges
        $gmcErn = College::find(121);
        if ($gmcErn) {
            $gmcErn->update([
                'city' => 'Ernakulam',
                'place' => 'HMT Colony, Kalamassery, Kochi',
            ]);
        }
        $gmcTvm = College::find(131);
        if ($gmcTvm) {
            $gmcTvm->update([
                'city' => 'Thiruvananthapuram',
                'place' => 'Medical College P.O., Thiruvananthapuram',
            ]);
        }
        $gmcKtm = College::find(122);
        if ($gmcKtm) {
            $gmcKtm->update([
                'city' => 'Kottayam',
                'place' => 'Arpookara, Kottayam',
            ]);
        }
    }

    private function findCollege(string $rawName, int $stateId): ?College
    {
        $normRaw = $this->normalizeName($rawName);

        // 0. Hardcoded direct maps for consolidated colleges
        $directMaps = [
            'government medical college kottayam' => 122,
            'government medical collge kottayum' => 122,
            'medical college thiruvananthpuram' => 131,
            'medical college thiruvanthpuram' => 131,
            'government medical college thiruvananthapuram' => 131,
            'government medical college ernakulam' => 121,
            'government medical college kochi' => 121,
            'government medical college parippalli kollam' => 125,
            'government medical collge parippally,kollam' => 125,
            'government medical college pathanamthitta' => 128,
            'government medical collge konni,pathanamthitta' => 128,
            'government medical college kasargod' => 129,
            'government medical collge kasaragod' => 129,
            'government medical college waynad' => 130,
            'government medical collge wayanad' => 130,
            'government medical college kannur' => 127,
            'government medical collge kannur' => 127,
            'government medical college manjeri' => 124,
            'government medical collge manjer,malappuram' => 124,
            'government medical college kozhikode' => 123,
            'government medical collge kozhikode' => 123,
            'government medical college idukki' => 103,
            'government medical collge idukki' => 103,
            'government medical college palakkad' => 107,
            'government medical collge palakkad' => 107,
            'government medical college thrissur' => 106,
            'government medical collge thrissur' => 106,
            'td medical college alapuzha' => 132,
            'govt.t d medical collge alappuzha' => 132,
            'santhosh medical college, ghaziabad (deemed)' => 435,
            'jagannath gupta institute of medical sciences & hospital, north kolkata' => 810,
            'pushpagiri institute of medical science thiruvalla' => 144,
            'sut accademy of medical sciences thiruvananthapuram' => 145,
            'amritha medical college' => 153,
            'al azhar medical college thodupuzha' => 152,
            'dr somervell memorial csi medical college karakonam' => 150,
            'bharat ratna late shri atal bihari vajpayee memorial government medical college' => 886,
            'shrimati indira gandhi memorial government medical college kanker' => 887,
            'dr yashwant singh parmar government medical college' => 874,
            'maharaja jajati keshari medical college and hospital jajpur' => 875,
            'government medical college and maharashtra post graduate institute of education and research nashik' => 879,
            'dr bhimrao ramji ambedkar government medical college kannauj' => 882,
            'rimt medical college and hospital mandi gobindgarh punjab' => 881,
            'maharishi markandeshwar institute of medical sciences research mullana ambala' => 636,
        ];
        if (isset($directMaps[$normRaw])) {
            $found = $this->allCollegesCache->firstWhere('college_id', $directMaps[$normRaw]);
            if ($found)
                return $found;
        }

        // Distinct check for Jagannath Gupta Kolkata (prevent matching North Kolkata)
        if (str_contains($normRaw, 'jagannath') && str_contains($normRaw, 'kolkata')) {
            if (!str_contains($normRaw, 'north')) {
                // Must not match North Kolkata!
                return $this->allCollegesCache->where('state_id', $stateId)->first(function ($c) {
                    $n = $this->normalizeName($c->college_name);
                    return str_contains($n, 'jagannath') && str_contains($n, 'kolkata') && !str_contains($n, 'north');
                });
            }
        }

        // 1. Exact name match (prefer active)
        $found = $this->allCollegesCache->where('is_active', 1)->firstWhere('college_name', $rawName);
        if ($found)
            return $found;
        $found = $this->allCollegesCache->firstWhere('college_name', $rawName);
        if ($found)
            return $found;

        // 2. Normalized in same state (prefer active)
        $found = $this->allCollegesCache->where('state_id', $stateId)->where('is_active', 1)->first(fn($c) => $this->normalizeName($c->college_name) === $normRaw);
        if ($found)
            return $found;
        $found = $this->allCollegesCache->where('state_id', $stateId)->first(fn($c) => $this->normalizeName($c->college_name) === $normRaw);
        if ($found)
            return $found;

        // 3. Normalized anywhere (prefer active)
        $found = $this->allCollegesCache->where('is_active', 1)->first(fn($c) => $this->normalizeName($c->college_name) === $normRaw);
        if ($found)
            return $found;

        // 4. Token match in state (prefer active)
        $tokens = $this->extractDistinctiveTokens($rawName);
        if (!empty($tokens)) {
            $bestScore = 0;
            $best = null;
            foreach ($this->allCollegesCache->where('state_id', $stateId)->where('is_active', 1) as $c) {
                // Directional protection (e.g. North vs non-North)
                $cNorm = $this->normalizeName($c->college_name);
                if (str_contains($normRaw, 'north') !== str_contains($cNorm, 'north'))
                    continue;
                if (str_contains($normRaw, 'south') !== str_contains($cNorm, 'south'))
                    continue;
                if (str_contains($normRaw, 'dental') !== str_contains($cNorm, 'dental'))
                    continue;

                $cTokens = $this->extractDistinctiveTokens($c->college_name);
                $common = array_intersect($tokens, $cTokens);
                if (count($common) > $bestScore) {
                    $bestScore = count($common);
                    $best = $c;
                }
            }
            if ($best && $bestScore >= count($tokens) * 0.5)
                return $best;
        }

        // 5. Token match across all colleges
        if (!empty($tokens)) {
            $bestScore = 0;
            $best = null;
            foreach ($this->allCollegesCache->where('is_active', 1) as $c) {
                $cNorm = $this->normalizeName($c->college_name);
                if (str_contains($normRaw, 'north') !== str_contains($cNorm, 'north'))
                    continue;
                if (str_contains($normRaw, 'south') !== str_contains($cNorm, 'south'))
                    continue;
                if (str_contains($normRaw, 'dental') !== str_contains($cNorm, 'dental'))
                    continue;

                $cTokens = $this->extractDistinctiveTokens($c->college_name);
                $common = array_intersect($tokens, $cTokens);
                if (count($common) > $bestScore) {
                    $bestScore = count($common);
                    $best = $c;
                }
            }
            if ($best && $bestScore >= count($tokens) * 0.7)
                return $best;
        }

        return null;
    }

    private function mapHeaders(array $headers): array
    {
        $map = [
            'type' => null,
            'state' => null,
            'city' => null,
            'location' => null,
            'course' => null,
            'fees_display' => null,
            'management_fee' => null,
            'nri_fee' => null,
            'total_seats' => null,
            'bed_capacity' => null,
            'college_website' => null,
            'dean_name' => null,
            'dean_email' => null,
            'dean_contact' => null,
            'principal_name' => null,
            'principal_email' => null,
            'principal_contact' => null,
            'nodal_name' => null,
            'nodal_email' => null,
            'nodal_contact' => null,
            'cutoffs' => []
        ];

        foreach ($headers as $colLetter => $rawH) {
            $h = strtoupper($this->cleanText($rawH));
            // Strip excel formula wrappers like =UPPER("...") or =LOWER("...")
            $h = preg_replace('/^=UPPER\(["\']?|["\']?\)$/i', '', $h);
            $h = preg_replace('/^=LOWER\(["\']?|["\']?\)$/i', '', $h);
            $h = trim($h, " '\"=");

            if (empty($h))
                continue;
            if ($colLetter === 'B' || preg_match('/^TYPE$/', $h))
                $map['type'] = $colLetter;
            elseif ($colLetter === 'C' || preg_match('/^STATE$/', $h))
                $map['state'] = $colLetter;
            elseif ($colLetter === 'D' || preg_match('/^CITY$/', $h))
                $map['city'] = $colLetter;
            elseif ($colLetter === 'E' || preg_match('/^(LOCATION|PLACE)$/', $h))
                $map['location'] = $colLetter;
            elseif ($colLetter === 'F' || preg_match('/^COURSE$/', $h))
                $map['course'] = $colLetter;
            elseif (preg_match('/FEES?(\s+|_)?DISPLAY/i', $h) || preg_match('/^FEE(\s+|_)?DISPLAY$/i', $h) || preg_match('/SEMI(\s+|_)?GOVT(\s+|_)?FEE/i', $h))
                $map['fees_display'] = $colLetter;
            elseif (preg_match('/MANAGEMENT(\s+|_)?FEE/i', $h) || preg_match('/MANAGEMENGT(\s+|_)?FEE/i', $h))
                $map['management_fee'] = $colLetter;
            elseif (preg_match('/NRI(\s+|_)?FEE/i', $h))
                $map['nri_fee'] = $colLetter;
            elseif (preg_match('/TOTAL(\s+|_)?SEATS/i', $h))
                $map['total_seats'] = $colLetter;
            elseif (preg_match('/BED(\s+|_)?CAPACITY/i', $h) || preg_match('/HOSPITAL(\s+|_)?BEDS/i', $h))
                $map['bed_capacity'] = $colLetter;
            elseif (preg_match('/(COLLEGE(\s+|_)?WEBSITE|WEBSITE)/i', $h))
                $map['college_website'] = $colLetter;
            elseif (preg_match('/DEAN(\s+|_)?NAME/i', $h))
                $map['dean_name'] = $colLetter;
            elseif (preg_match('/DEAN(\s+|_)?EMAIL/i', $h))
                $map['dean_email'] = $colLetter;
            elseif (preg_match('/DEAN(\s+|_)?(CONTACT|NUMBER|PHONE)/i', $h))
                $map['dean_contact'] = $colLetter;
            elseif (preg_match('/(PRINCIPAL|PRINCIPLE)(\s+|_)?NAME/i', $h))
                $map['principal_name'] = $colLetter;
            elseif (preg_match('/(PRINCIPAL|PRINCIPLE)(\s+|_)?EMAIL/i', $h))
                $map['principal_email'] = $colLetter;
            elseif (preg_match('/(PRINCIPAL|PRINCIPLE)(\s+|_)?(CONTACT|NUMBER|PHONE)/i', $h))
                $map['principal_contact'] = $colLetter;
            elseif (preg_match('/NODAL(\s+|_)?(OFFICER(\s+|_)?|)NAME/i', $h))
                $map['nodal_name'] = $colLetter;
            elseif (preg_match('/NODAL(\s+|_)?(OFFICER(\s+|_)?|)EMAIL/i', $h))
                $map['nodal_email'] = $colLetter;
            elseif (preg_match('/NODAL(\s+|_)?(OFFICER(\s+|_)?|)(CONTACT|NUMBER|PHONE)/i', $h))
                $map['nodal_contact'] = $colLetter;
            elseif (preg_match('/\b(2024|2025)\b/', $h)) {
                $m = $this->parseCutoffHeader($h);
                if ($m)
                    $map['cutoffs'][$colLetter] = $m;
            }
        }
        return $map;
    }

    private function parseCutoffHeader(string $h): ?array
    {
        $year = 2025;
        if (preg_match('/\b(2024|2025)\b/', $h, $ym))
            $year = (int) $ym[1];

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
        if (empty($cat))
            $cat = 'UR';

        if (in_array($cat, ['GENERAL', 'GEN', 'OPEN', 'UR', 'GENERAK'])) {
            $cat = 'UR';
        }

        return ['year' => $year, 'quota' => $quota, 'category' => $cat, 'header' => $h];
    }

    private function mapCollegeType(string $sheetName, string $typeVal): int
    {
        $t = strtolower(trim($typeVal));
        if (str_contains($t, 'cent'))
            return 3;
        if (str_contains($t, 'deem'))
            return 2;
        if (str_contains($t, 'pvt') || str_contains($t, 'priv'))
            return 1;
        if (str_contains($t, 'govt'))
            return 0;

        if (str_contains($sheetName, 'central'))
            return 3;
        if (str_contains($sheetName, 'deemed'))
            return 2;
        if (str_contains($sheetName, 'pvt'))
            return 1;
        return 0; // default govt
    }

    private function normalizeName(string $name): string
    {
        $n = strtolower($name);
        $n = preg_replace('/\b(govt\.|govt|government)\b/i', 'government', $n);
        $n = preg_replace('/\b(collge|colleg|clg|college)\b/i', 'college', $n);
        $n = preg_replace('/\b(instt|inst\.|institute)\b/i', 'institute', $n);
        $n = preg_replace('/\b(hos\.|hosp\.|hospital)\b/i', 'hospital', $n);
        $n = preg_replace('/\(.*?\)/', '', $n);
        $n = preg_replace('/[^a-z0-9]/', ' ', $n);
        return trim(preg_replace('/\s+/', ' ', $n));
    }

    private function extractDistinctiveTokens(string $name): array
    {
        $cleaned = $this->normalizeName($name);
        $stop = [
            'government',
            'medical',
            'college',
            'hospital',
            'institute',
            'sciences',
            'research',
            'centre',
            'center',
            'and',
            'the',
            'of',
            'for',
            'in',
            'dist',
            'district',
            'city',
            'state',
            'university',
            'society',
            'trust',
            'memorial',
            'pvt',
            'ltd',
            'road',
            'campus'
        ];
        $tokens = array_filter(explode(' ', $cleaned));
        $filtered = [];
        foreach ($tokens as $t) {
            if (strlen($t) > 2 && !in_array($t, $stop))
                $filtered[] = $t;
        }
        return array_values($filtered);
    }

    private function cleanText(?string $str): string
    {
        if (!$str)
            return '';
        $str = str_replace(["\xc2\xa0", "\xa0"], ' ', $str);
        return trim(preg_replace('/\s+/', ' ', $str));
    }

    private function extractEmail(?string $str): ?string
    {
        if (!$str)
            return null;
        if (preg_match('/[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}/', $str, $m))
            return $m[0];
        return null;
    }

    private function cleanContact(?string $str): ?string
    {
        if (!$str)
            return null;
        $cleaned = trim(str_replace(["\r", "\n"], ', ', $str));
        return substr($cleaned, 0, 255);
    }
}
