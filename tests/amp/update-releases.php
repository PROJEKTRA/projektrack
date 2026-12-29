<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

/*
 * For tests/amp/update.sh (S-1879, S-1880): makes out of one built release
 * three, signed with a key made here, in folders of their own:
 *   from     0.30.1, the one that is installed
 *   good     0.31.1, with a change of the database
 *   database 0.31.1, whose change of the database fails in the middle
 *   web      0.31.1, which answers with an error
 * Usage: update-releases.php <built ZIP> <output folder>
 */

[, $source, $out] = $argv;
$pair = sodium_crypto_sign_keypair();
$public = base64_encode(sodium_crypto_sign_publickey($pair));

$change = <<<'PHP'
    <?php
    use Illuminate\Database\Migrations\Migration;
    use Illuminate\Database\Schema\Blueprint;
    use Illuminate\Support\Facades\DB;
    use Illuminate\Support\Facades\Schema;
    return new class extends Migration {
        public function up(): void
        {
            Schema::table('time_entries', fn (Blueprint $table) => $table->string('synthetic', 20)->default('x'));
            Schema::create('synthetic_things', fn (Blueprint $table) => $table->id());
            DB::table('time_entries')->update(['duration_minutes' => 1]);
            DB::table('number_sequences')->delete();
            touch(storage_path('in-migrate'));
            while (is_file(storage_path('slow-migrate'))) {
                sleep(1);
                clearstatcache();
            }
            // FAIL
        }
    };
    PHP;

foreach (['from' => '0.30.1', 'good' => '0.31.1', 'database' => '0.31.1', 'web' => '0.31.1'] as $name => $version) {
    mkdir("{$out}/{$name}", 0777, true);
    $zip = "{$out}/{$name}/projektrack-{$version}.zip";
    $in = new ZipArchive;
    $to = new ZipArchive;
    $in->open($source) === true && $to->open($zip, ZipArchive::CREATE | ZipArchive::EXCL) === true || exit('The ZIP cannot be opened.');
    $root = (string) strstr((string) $in->getNameIndex(0), '/', true);
    $files = [];
    for ($i = 0; $i < $in->numFiles; $i++) {
        $path = substr((string) $in->getNameIndex($i), strlen($root) + 1);
        if ($path !== '' && ! str_ends_with($path, '/') && $path !== 'files.sha256') {
            $files[$path] = (string) $in->getFromIndex($i);
        }
    }
    $files['VERSION'] = $version."\n";
    $files['resources/release/public-keys.txt'] .= "\n{$public}\n";
    if ($name === 'from') {
        // Belongs to this version only, so it has to be gone afterwards.
        $files['app/OnlyOld.php'] = "<?php\n";
        $files['public/only-old.txt'] = 'old';
    } else {
        $files['database/migrations/2099_01_01_000000_synthetic.php'] = $name === 'database' ? str_replace('// FAIL', "throw new RuntimeException('broken on purpose');", $change) : ($name === 'good' ? str_replace(["            DB::table('time_entries')->update(['duration_minutes' => 1]);\n", "            DB::table('number_sequences')->delete();\n"], '', $change) : $change);
        $files['public/only-new.txt'] = 'new';
    }
    if ($name === 'web') {
        $files['public/index.php'] = str_replace('// Register the Composer autoloader', "http_response_code(500);\nexit;\n// Register the Composer autoloader", $files['public/index.php']);
    }
    $list = '';
    foreach ($files as $path => $content) {
        $to->addFromString("projektrack-{$version}/{$path}", $content);
        if (! str_starts_with($path, 'storage/') && ! str_starts_with($path, 'bootstrap/cache/')) {
            $list .= hash('sha256', $content).'  '.$path."\n";
        }
    }
    $to->addFromString("projektrack-{$version}/files.sha256", $list);
    $to->close() || exit('The ZIP cannot be written.');
    $sums = hash_file('sha256', $zip).'  '.basename($zip)."\n";
    file_put_contents("{$out}/{$name}/SHA256SUMS", $sums);
    file_put_contents("{$out}/{$name}/SHA256SUMS.sig", sodium_crypto_sign_detached($sums, sodium_crypto_sign_secretkey($pair)));
}
