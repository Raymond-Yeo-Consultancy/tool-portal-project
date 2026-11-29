<?php
/*
 * Sets the family passcode and the parent passcode for Primary Science Lab.
 * Run it yourself on the server, from the folder that holds "public" and "lib":
 *     php set-passcodes.php
 * It asks for each passcode twice (nothing shows as you type) and saves only a
 * scrambled form in private/passcodes.php. The passcodes themselves are not stored
 * anywhere. Run it again at any time to change them.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$private = __DIR__ . '/private';
if (!is_dir($private) && !mkdir($private, 0770, true)) { fwrite(STDERR, "Cannot create the private folder at $private\n"); exit(1); }

function ask(string $label): string {
    while (true) {
        fwrite(STDOUT, "$label: ");
        system('stty -echo 2>/dev/null');
        $a = rtrim((string) fgets(STDIN), "\r\n");
        system('stty echo 2>/dev/null');
        fwrite(STDOUT, "\nType it again: ");
        system('stty -echo 2>/dev/null');
        $b = rtrim((string) fgets(STDIN), "\r\n");
        system('stty echo 2>/dev/null');
        fwrite(STDOUT, "\n");
        if ($a !== $b) { fwrite(STDOUT, "They did not match. Try again.\n"); continue; }
        if (strlen($a) < 12) { fwrite(STDOUT, "Please use at least 12 characters. Three or four random words work well.\n"); continue; }
        return $a;
    }
}
fwrite(STDOUT, "Family passcode: the boys type this once on each device to open the site.\n");
$family = ask('New family passcode');
fwrite(STDOUT, "Parent passcode: opens the Parent Report and the answer sheet. Keep it from the boys.\n");
$parent = ask('New parent passcode');
if ($family === $parent) { fwrite(STDERR, "The two passcodes must be different. Nothing was changed.\n"); exit(1); }

$file = $private . '/passcodes.php';
$text = "<?php\n// Made by set-passcodes.php. These are scrambled; the passcodes cannot be read from them.\nreturn " .
    var_export(['family' => password_hash($family, PASSWORD_DEFAULT), 'parent' => password_hash($parent, PASSWORD_DEFAULT), 'set' => date('c')], true) . ";\n";
if (file_put_contents($file, $text, LOCK_EX) === false) { fwrite(STDERR, "Could not write $file\n"); exit(1); }
chmod($file, 0640);
fwrite(STDOUT, "Saved. Devices that are already signed in stay signed in; to sign everyone out, delete the files in private/sessions.\n");
