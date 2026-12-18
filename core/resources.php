<?php
chdir(dirname(__FILE__, 2));
require_once 'info.php';

/**
 * Allows formatting text in the command line.
 */
class cli_formatter{
    /**
     * Fills the command line with a certain color.
     *
     * @param string $colour The color to fill the cmd window with.
     * @param integer $width The number of columns in the cmd window.
     * @param integer $height The number of rows in the cmd window.
     * @return void
     */
    public static function fill(string $colour, int $width=120, int $height=29):void{
        self::clear();
        $string = '';
        $i = 1;
        while($i < $height+1){
            $string .= str_repeat(" ",$width);
            if($i < $height){
                $string .= "\n";
            }
            $i++;
        }
        echo self::formatLine($string,$colour,false,true,"reverse");
    }
    /**
     * Makes the windows warning noise.
     *
     * @return void
     */
    public static function ding():void{
        echo "\007";
    }
    /**
     * Formats a string using command line styles.
     *
     * @param string $string The string to format.
     * @param string|false $colour The color of the text.
     * @param string|false $background The background color for the text.
     * @param boolean $newline Weather to add a newline character at the end of the string.
     * @param string|false $attributes A comma seperated list with no spaces of style attributes.
     * @return string The formatted string.
     */
    public static function formatLine(string $string, string|false $colour=false, string|false $background=false, bool $newline=true, string|false $attributes=false):string{

        //Based on https://gist.github.com/donatj/1315354

        $colourValues = array(
            'bold'         => '1',    'dim'          => '2',
            'black'        => '0;30', 'dark_gray'    => '1;30',
            'blue'         => '0;34', 'light_blue'   => '1;34',
            'green'        => '0;32', 'light_green'  => '1;32',
            'cyan'         => '0;36', 'light_cyan'   => '1;36',
            'red'          => '0;31', 'light_red'    => '1;31',
            'purple'       => '0;35', 'light_purple' => '1;35',
            'brown'        => '0;33', 'yellow'       => '1;33',
            'light_gray'   => '0;37', 'white'        => '1;37',
            'normal'       => '0;39'
        );
        $backgroundValues = array(
            'black'        => '40',   'red'          => '41',
            'green'        => '42',   'yellow'       => '43',
            'blue'         => '44',   'magenta'      => '45',
            'cyan'         => '46',   'light_gray'   => '47',
        );
        $attributeValues = array(
            'underline'    => '4',    'blink'        => '5', 
            'reverse'      => '7',    'hidden'       => '8',
        );
    
        $output = '';
    
        if($colour !== false){
            if(isset($colourValues[$colour])){
                $output .= "\033[";
                $output .= $colourValues[$colour] . "m";
            }
        }
    
        if($background !== false){
            if(isset($backgroundValues[$background])){
                $output .= "\033[";
                $output .= $backgroundValues[$background] . "m";
            }
        }
    
        if($attributes !== false){
            $attributesArray = array();
            if(strpos($attributes,",") !== false){
                $attributesArray = explode(",",$attributes);
            }
            else{
                $attributesArray[0] = $attributes;
            }
            foreach($attributesArray as $attribute){
                if(isset($attributeValues[$attribute])){
                    $output .= "\033[";
                    $output .= $attributeValues[$attribute] . "m";
                }
            }
        }
    
        $output .= $string . "\033[0m";
    
        if($newline){
            $output .= "\n";
        }
    
        return $output;
    }
    /**
     * Clears the text in the cmd window.
     *
     * @return void
     */
    public static function clear():void{
        echo chr(27) . chr(91) . 'H' . chr(27) . chr(91) . 'J';
    }
}
/**
 * Allows some basic command execution.
 */
class cmd{
    /**
     * Find a command on PATH.
     * @param string $name The name of the command.
     * @return null|string Returns the absolute path to the command on success or null on failure.
     */
    public static function which(string $name):?string{
        if(!preg_match('/^[\w.+-]+$/', $name)){
            return null;
        }
        $win = PHP_OS_FAMILY === 'Windows';
        exec(($win ? 'where ' : 'command -v ') . $name . ($win ? ' 2>nul' : ' 2>/dev/null'), $out, $code);
        $first = trim($out[0] ?? '');
        return ($code === 0 && $first !== '') ? $first : null;
    }
    /**
     * Makes an executable callable by name from any new process, on Windows and Linux.
     * Windows: adds the executable's folder to the user PATH. Linux: links it into /usr/local/bin (needs root or sudo).
     * Does nothing if the command already works.
     *
     * @param string $exe The full path of the executable.
     * @param string|null $as The command name, defaults to the file name without extension. Linux only, for a different name (e.g. 7zz as 7z).
     * @return boolean Whether the command can be run by name now.
     */
    public static function addToPath(string $exe, ?string $as=null):bool{
        $fileName = pathinfo($exe, PATHINFO_FILENAME);
        $name = $as ?? $fileName;

        if(self::which($name)){
            return true;
        }
        if(!is_file($exe)){
            mklog(3, "Cannot add $exe to PATH: file not found");
            return false;
        }

        if(PHP_OS_FAMILY === 'Windows'){
            if(strcasecmp($name, $fileName) !== 0){
                mklog(3, "Cannot add $exe to PATH as $name: Windows uses the file name");
                return false;
            }
            if(!windowscmd::addToUserPath(dirname($exe))){
                return false;
            }
        }
        elseif(!linuxcmd::linkToPath($exe, $name)){
            return false;
        }

        if(!self::which($name)){
            mklog(3, "Added $exe to PATH but $name still cannot be found");
            return false;
        }
        return true;
    }
    /**
     * Runs a command in a new terminal window.
     * Windows: new cmd window. Linux desktop: first terminal emulator found.
     * WSL: new Windows console window running the current distro, via Windows interop.
     *
     * @param string $command The command to run.
     * @param boolean $keepOpen Whether to keep the new window open after the command finishes.
     * @return void
     */
    public static function newWindow(string $command, bool $keepOpen=false):void{
        mklog(1, 'Starting process with command ' . $command);
        $env = sysenv::terminalInfo();

        // WSL has no Linux desktop, but we can open a window on the Windows desktop via interop.
        // Require an interactive (non-SSH) session so the window lands on a desktop the user can see.
        $isWSL = $env['wsl'] && $env['interactive'];

        if(!$env['desktop'] && !$isWSL){
            mklog(3, "You cannot run newWindow in this environment");
            return;
        }

        if(PHP_OS_FAMILY === 'Windows'){
            pclose(popen('start cmd.exe /' . ($keepOpen ? "k" : "c") . ' "' . escapeshellcmd($command) . '"','r'));
        }
        elseif($isWSL){
            // cmd.exe is normally on PATH under WSL; fall back to the default mount location
            $cmdExe = trim((string) shell_exec('which cmd.exe 2>/dev/null'));
            if($cmdExe === '' && is_executable('/mnt/c/Windows/System32/cmd.exe')){
                $cmdExe = '/mnt/c/Windows/System32/cmd.exe';
            }
            if($cmdExe === ''){
                mklog(3, "Failed to find cmd.exe (is WSL interop disabled?)");
                return;
            }

            // Write the command to a temp script so it never has to survive cmd.exe's
            // quoting rules - only a plain file path crosses over to the Windows side.
            $script = tempnam(sys_get_temp_dir(), 'newwin_');
            if($script === false){
                mklog(3, "Failed to create temp script for newWindow");
                return;
            }

            $lines = [
                '#!/bin/bash',
                'rm -f -- ' . escapeshellarg($script), // self-clean; bash already has the file open
                'cd ' . escapeshellarg((string) getcwd()),
                $command,
            ];
            if($keepOpen){
                $lines[] = 'exec bash';
            }
            file_put_contents($script, implode("\n", $lines) . "\n");

            // Target the same distro we're running in (falls back to the default distro)
            $distro    = getenv('WSL_DISTRO_NAME');
            $distroArg = $distro ? '-d ' . escapeshellarg($distro) . ' ' : '';

            // "start" opens a new console window (or Windows Terminal, if it's set as the default terminal)
            shell_exec(
                escapeshellarg($cmdExe) . ' /c start wsl.exe ' . $distroArg . '-e bash ' . escapeshellarg($script)
                . ' >/dev/null 2>&1 &'
            );
        }
        else{
            $terminal = null;

            // The desktop's own terminal first (Konsole on KDE Plasma, which can also have gnome-terminal), then any.
            $terminals = ['gnome-terminal', 'konsole', 'xfce4-terminal', 'lxterminal', 'xterm'];
            $desktop = strtolower((string) getenv('XDG_CURRENT_DESKTOP'));
            $own = match(true){
                str_contains($desktop, 'kde')  => 'konsole',
                str_contains($desktop, 'xfce') => 'xfce4-terminal',
                str_contains($desktop, 'lxde') => 'lxterminal',
                default                        => 'gnome-terminal',
            };
            $terminals = array_values(array_unique(array_merge([$own], $terminals)));

            foreach($terminals as $term){
                if(shell_exec("which $term 2>/dev/null")){
                    $terminal = $term;
                    break;
                }
            }

            if($terminal){
                $escapedCwd = escapeshellarg(getcwd());

                // Build the inner bash command
                $innerCmd = $keepOpen ? "$command; bash" : $command;

                $escapedCmd = escapeshellarg($innerCmd);

                $launch = match($terminal){
                    'gnome-terminal' => "gnome-terminal --working-directory=$escapedCwd -- bash -c $escapedCmd",
                    'konsole'        => "konsole --workdir $escapedCwd -e bash -c $escapedCmd",
                    'xfce4-terminal' => "xfce4-terminal --working-directory=$escapedCwd -e bash -c $escapedCmd",
                    'lxterminal'     => "lxterminal --working-directory=$escapedCwd -e bash -c $escapedCmd",
                    'xterm'          => "cd $escapedCwd && xterm -e bash -c $escapedCmd",
                    default          => null,
                };

                if($launch){
                    // Fully detached: with nothing connected to PHP's output, shell_exec() doesn't wait for terminals that stay running
                    // (Konsole runs its own window, gnome-terminal only asks a server to and exits), and in a session of its own,
                    // closing this terminal doesn't close the new one.
                    $detached = escapeshellarg($launch) . ' </dev/null >/dev/null 2>&1';
                    if(shell_exec('command -v setsid 2>/dev/null')){
                        shell_exec('setsid -f sh -c ' . $detached);
                    }
                    else{
                        shell_exec('nohup sh -c ' . $detached . ' &');
                    }
                    return;
                }
            }
            mklog(3, "Failed to find terminal program");
        }
    }
    /**
     * Runs a command using exec().
     *
     * @param string $command The command to be run.
     * @param boolean $silent Weather to redirect the command stdout and stderr to null.
     * @param boolean $returnOutput Weather to return the output of the command.
     * @param int $expectedExit The expected exit code for the command.
     * @return boolean|array If returnOutput is false, the return is a boolean that is true if the commands exit code was equal to the expected exit code, if returnOutput is true then an array of lines is returned.
     */
    public static function run(string $command, bool $silent=false, bool $returnOutput=false, int $expectedExit=0):bool|array{
        if($silent){
            if(PHP_OS_FAMILY === 'Linux'){
                $command .= " > /dev/null 2>&1";
            }
            else{
                $command .= " >nul 2>&1";
            }
        }

        mklog(0, "Running command " . $command);

        exec($command, $output, $result);

        if($returnOutput){
            return $output;
        }

        if($result === $expectedExit){
            return true;
        }

        return false;
    }
    /**
     * @deprecated
     */
    public static function returnNewWindow(string $command):string|false|null{
        return shell_exec($command);
    }
    /**
     * Returns the name of the start script.
     *
     * @return string The name of the start script.
     */
    public static function startScript():string{
        if(isset($_SERVER['LAUNCHER_SCRIPT'])){
            return $_SERVER['LAUNCHER_SCRIPT'];
        }
        if(PHP_OS_FAMILY !== 'Linux'){
            return 'start.bat';
        }
        // Started without a start script: the one for this distribution's package manager, if it is here.
        $script = linuxcmd::packageManager() === 'dnf' ? 'start-fedora.sh' : 'start-ubuntu.sh';
        return is_file($script) ? './' . $script : 'start.sh';
    }
    /**
     * Quotes one command line argument for the current platform, ready to put in a command string for exec() and similar.
     * Windows: always double quoted using Windows command line rules. Linux: escapeshellarg().
     *
     * @param string $value The argument to quote.
     * @return string The quoted argument.
     */
    public static function arg(string $value):string{
        if(PHP_OS_FAMILY !== 'Windows'){
            return escapeshellarg($value);
        }

        // processArg() leaves simple values unquoted, but exec() runs commands through cmd.exe, where & | < > ^ ( ) have
        // special meanings outside quotes, so always quote. Trailing backslashes are doubled so they don't escape the closing quote.
        $quoted = windowscmd::processArg($value);
        return str_starts_with($quoted, '"') ? $quoted : '"' . preg_replace('/(\\\\+)$/', '$1$1', $value) . '"';
    }
}
/**
 * Allows you to create command line tables.
 */
class commandline_list{
    /**
     * Turns some data into a table.
     *
     * @param array $columnNames Either a list of column names or an array of column names as keys and column widths as values.
     * @param array $rowsData A list containing row information, each row information is a list of strings to put into the table cells.
     * @return string The table.
     */
    public static function table(array $columnNames=[], array $rowsData=[]):string{
        $width = 1;
        if(array_is_list($columnNames)){
            foreach($columnNames as $index => $text){
                $columnNames[$text] = strlen(trim($text));
                unset($columnNames[$index]);
            }
        }

        $columnWidths = [];
        foreach($columnNames as $text => $length){
            $width += $length +4;
            $columnWidths[] = $length;
        }
        
        $output = self::tableLine($width);
        $output .= self::tableRow($columnNames) . "\n";
        $output .= preg_replace('/[^|]/', "-", self::tableRow($columnNames)) . "\n";

        foreach($rowsData as $rowData){
            $output .= self::tableRow($rowData,$columnWidths) . "\n";
        }

        $output .= self::tableLine($width);

        return $output;
    }
    /**
     * Limits the length of a string, if the string is over the given length, the string will be cut off at -2 length and have ".." added so the total length is the given length.
     *
     * @param string $string The string to be limited.
     * @param integer $length The desired length.
     * @return string The limited string.
     */
    public static function stringLengthLimit(string $string, int $length):string{
        if($length < 3){
            $length = 3;
        }
        if(strlen(trim($string)) > $length){
            $string = substr($string,0,$length-2) . "..";
        }
        return $string;
    }
    /**
     * Takes in a row of information and turns it into a string representing the row.
     *
     * @param array $data Either a list of values to be put into the table, or an array where the keys are the values to put into the table and the values are the width of the columns.
     * @param array $columnWidths A list of column widths, only used when $data is a list.
     * @return string
     */
    public static function tableRow(array $data, array $columnWidths=[]):string{
        if(!array_is_list($data)){
            $columnWidths = array_values($data);
            $data = array_keys($data);
        }
        elseif(count($columnWidths) < count($data)){
            return "ERROR";
        }

        $output = '|';
        $i = 0;
        foreach($columnWidths as $length){
            if(isset($data[$i])){
                $output .= ' ' . str_pad(self::stringLengthLimit(data_types::convert_to_string($data[$i]),$length),$length," ",STR_PAD_RIGHT) . '  |';
            }
            else{
                $output .= ' ' . str_repeat(" ",$length) . '  |';
            }
            $i++;
        }
        return $output;
    }
    /**
     * Generates a horizontal table seperator.
     *
     * @param integer $width The width of the table.
     * @return string The seperator string.
     */
    public static function tableLine(int $width):string{
        return "|" . str_repeat("-",$width-2) . "|\n";
    }
}
/**
 * Type management.
 */
class data_types{
    /**
     * Converts a string to a fitting type.
     *
     * @param string $value The string to convert.
     * @return integer|float|boolean|string The converted value.
     */
    public static function convert_string(string $value):int|float|bool|string{
        $return = $value;
        if(is_numeric($value)){
            //Check if the string contains a point
            if(strpos($value,'.')){
                //Convert string to float
                $return = floatval($value);
            }
            else{
                //Convert string to integer
                $return = intval($value);
            }
        }
        elseif(in_array(strtolower($value), ["true","false"])){
            //convert string to boolean
            $return = strtolower($value) === "true";
        }
        return $return;
    }
    /**
     * Converts a string/float/integer/boolean to a string.
     *
     * @param string|float|integer|boolean $value The value to be converted.
     * @return string The value as a string.
     */
    public static function convert_to_string(string|float|int|bool $value):string{
        $return = "";
        if(is_string($value)){
            $return = $value;
        }
        elseif(is_float($value) || is_int($value)){
            $return = (string) $value;
        }
        elseif(is_bool($value)){
            $return = $value ? "true" : "false";
        }

        return $return;
    }
    /**
     * Converts some xml into a readable array.
     *
     * @param string $xml The xml string.
     * @return array The decoded values.
     */
    public static function xmlStringToArray(string $xml):array{
        $xml1 = simplexml_load_string($xml);
        return json_decode(json_encode($xml1),true);
    }
    /**
     * Converts an array into a string representation that can be given to eval.
     *
     * @param array $data The data to convert.
     * @return string The core string representation.
     */
    public static function array_to_eval_string(array $data):string{
        $string = '[';
        foreach($data as $key => $value){
            if(is_int($key)){
                $keytext = $key;
            }
            else{
                $keytext = '"' . $key . '"';
            }
            
            $valuetext = self::convert_to_eval_string($value);
            $string .= $keytext . '=>' . $valuetext . ',';
        }
        $string = substr($string, 0, -1) . ']';
        return $string;
    }
    /**
     * Converts a value into a code string representation.
     *
     * @param array|string|float|integer|boolean $value The value to be converted.
     * @return string The code string representation.
     */
    public static function convert_to_eval_string(array|string|float|int|bool $value):string{
        $return = "";
        if(is_array($value)){
            $return = self::array_to_eval_string($value);
        }
        elseif(is_string($value)){
            $return = '"' . $value . '"';
        }
        elseif(is_float($value) || is_int($value)){
            $return = (string) $value;
        }
        elseif(is_bool($value)){
            $return = $value ? "true" : "false";
        }

        return $return;
    }
    /**
     * Checks if a given array matches a template.
     *
     * @param array $data The data to test.
     * @param array $expected An array with the same keys and structure as the expected data, but the values are either arrays or a string saying the type of data (from gettype()) that should be there.
     * @return boolean Weather the data matched the expected layout and types.
     */
    public static function validateData(array $data, array $expected):bool{
        foreach($expected as $expectedName => $expectedType){
            if(!isset($data[$expectedName])){
                return false;
            }

            if(is_array($expectedType)){
                if(!is_array($data[$expectedName])){
                    return false;
                }

                if(!self::validateData($data[$expectedName], $expectedType)){
                    return false;
                }

                continue;
            }
            
            if(gettype($data[$expectedName]) !== $expectedType){
                return false;
            }
        }

        return true;
    }
}
/**
 * Download a file.
 */
class downloader{
    private static $lastProgressUpdate = 0;
    /**
     * Downloads a file and shows a progress bar.
     *
     * @param string $url The url to download from.
     * @param string $outFile The file to save the data to.
     * @return boolean Indicates success.
     */
    public static function downloadFile(string $url, string $outFile):bool{
        mklog(1, 'Downloading file ' . basename($url));

        if(is_file($outFile)){
            mklog(2, 'The download destination already exists');
            return false;
        }

        $destDir = dirname($outFile);
        if(!empty($destDir)){
            if(!files::ensureFolder($destDir)){
                return false;
            }
        }

        $return = false;
        
        $curl = curl_init();
        $file = fopen($outFile, 'wb');

        curl_setopt_array($curl, [
            CURLOPT_URL => $url,
            CURLOPT_HEADER => false,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_FILE => $file,
            CURLOPT_PROGRESSFUNCTION => ['downloader', 'curlProgress'],
            CURLOPT_NOPROGRESS => false,
            CURLOPT_FAILONERROR => true,
            CURLOPT_USERAGENT => self::userAgent(),
        ]);

        mklog(0, "Retreiving file from " . $url);
        @curl_exec($curl);
        echo "\n";

        if(curl_errno($curl) === 0){
            $return = true;
        }
        else{
            mklog(2, 'Download error: ' . curl_error($curl));
        }

        if(!@fclose($file)){
            mklog(2, 'Failed to close output file ' . $outFile);
        }

        if(!is_file($outFile)){
            mklog(2, 'The output file ' . $outFile . ' doesnt exist after downloading');
            $return = false;
        }

        if(!$return){
            @unlink($outFile);
        }
        
        return $return;
    }
    /**
     * The User-Agent sent with every request, e.g. "some_api/1.1.0 PHP-CLI/2.6.0 (https://github.com/tomgriffiths-net/php-cli)".
     * Names the package making the request and its version (when a package is making it), then PHP-CLI and a contact URL,
     * as APIs like PaperMC's require.
     */
    public static function userAgent():string{
        $agent = 'PHP-CLI/' . PHP_CLI_VERSION . ' (https://github.com/tomgriffiths-net/php-cli)';

        // pkgmgr isn't loaded in updateini.php, so requests there just name PHP-CLI.
        if(!class_exists('pkgmgr', false)){
            return $agent;
        }

        // The nearest loaded package in the call stack is the one making the request.
        $packages = pkgmgr::getLoadedPackages();
        foreach(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame){
            $class = $frame['class'] ?? null;
            // The version check keeps odd characters from a malformed information.json out of the header.
            if(is_string($class) && is_string($packages[$class] ?? null) && preg_match('/^[0-9A-Za-z.+-]+$/', $packages[$class]) === 1){
                return $class . '/' . $packages[$class] . ' ' . $agent;
            }
        }
        return $agent;
    }

    private static function curlProgress($resource, $download_size = 0, $downloaded = 0, $upload_size = 0, $uploaded = 0):void{
        if($download_size > 0 && $downloaded > 0){
            $currentTime = microtime(true);
            if($currentTime - self::$lastProgressUpdate < 0.1){
                return;
            }
            self::$lastProgressUpdate = $currentTime;

            echo files::progressTracker($download_size, $downloaded);
        }
    }
}
/**
 * Extension management.
 */
class extensions{
    //Windows
    /**
     * WINDOWS ONLY - Gets an extensions zip url from pecl.php.net.
     *
     * @param string $extension The name of the extension on pecl.
     * @return string|null The url on success or null on failure.
     */
    public static function windowsPeclUrl(string $extension):?string{
        if(!preg_match('/^[a-z0-9_-]{1,64}$/', $extension)){
            mklog(3, "Invalid extension name $extension");
            return false;
        }

        if(!extension_loaded('openssl')){
            mklog(3, "OpenSSL extension not enabled, this is needed to access pecl.php.net");
            return false;
        }

        $version = trim(@file_get_contents("https://pecl.php.net/rest/r/$extension/stable.txt"));
        if(!$version){
            mklog(3, "Failed to get latest version for $extension");
            return null;
        }

        $build    = self::buildInfo();
        $phpVer   = self::phpVersion();
        $arch     = PHP_INT_SIZE === 8 ? 'x64' : 'x86';
        $filename = "php_$extension-$version-$phpVer-" . $build['ts'] . "-" . $build['vs'] . "-$arch.zip";
        $url      = "https://windows.php.net/downloads/pecl/releases/$extension/$version/$filename";

        // HEAD request to confirm the file actually exists
        $headers = @get_headers($url);
        if(!$headers || !str_contains($headers[0], '200')){
            mklog(3, "Could not get compatible version for $extension");
            return null;
        }

        return $url;
    }
    /**
     * WINDOWS ONLY - Downloads and unzips a pecl.php.net extension.
     *
     * @param string $extension the pecl extension name.
     * @param string|null $dest_dir The directory to unzip the extension dll to, if null the current php.ini extension_dir is used.
     * @return boolean Weather the extension was downloaded and unzipped successfully.
     */
    public static function windowsInstallPeclExtension(string $extension, ?string $dest_dir=null):bool{
        $url = self::windowsPeclUrl($extension);
        if(!$url){
            mklog(2, "No Windows build found for $extension matching your PHP config");
            return false;
        }

        $dest_dir = $dest_dir ?? ini_get('extension_dir');
        if(!$dest_dir){
            mklog(3, 'Could not determine extension directory');
            return false;
        }

        $filename = basename($url);
        $tmp_zip  = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $filename;

        // download zip to temp
        mklog(1, "Downloading $filename");
        $zip_data = file_get_contents($url);
        if(!$zip_data){
            mklog(3, "Failed to download $filename");
            return false;
        }
        if(!file_put_contents($tmp_zip, $zip_data)){
            mklog(3, "Failed to save $filename");
            return false;
        }

        // extract just the dll
        $zip = new ZipArchive();
        if($zip->open($tmp_zip) !== true){
            mklog(3, "Failed to open zip $tmp_zip");
            unlink($tmp_zip);
            return false;
        }

        $dll_name = "php_$extension.dll";
        $dest     = rtrim($dest_dir, '\\/') . "/" . $dll_name;

        if($zip->locateName($dll_name) === false){
            mklog(3, "Could not find $dll_name in downloaded zip");
            $zip->close();
            unlink($tmp_zip);
            return false;
        }

        if(!file_put_contents($dest, $zip->getFromName($dll_name))){
            mklog(3, "Failed to save dll from downloaded zip to extension dir");
            $zip->close();
            unlink($tmp_zip);
            return false;
        }

        $zip->close();
        unlink($tmp_zip);

        mklog(1, "Installed $dll_name to $dest");
        return true;
    }
    //Linux
    /**
     * LINUX ONLY - Ensures PHP's extensions can be installed: on apt distributions (Ubuntu) the ondrej/php repository is enabled,
     * on dnf ones (Fedora) the distribution's own repositories have PHP's extensions, so there is nothing to do.
     *
     * @return boolean Weather the repository is enabled.
     */
    public static function linuxEnsurePhpRepo():bool{
        if(linuxcmd::packageManager() === 'dnf'){
            return true;
        }
        // Check if the ondrej/php repo is already present
        exec("grep -rq 'ondrej/php' /etc/apt/sources.list /etc/apt/sources.list.d/ 2>/dev/null", $_, $grepExit);
        if($grepExit === 0){
            //grep found the apt repo exists
            return true;
        }

        // Ensure add-apt-repository is available
        exec("command -v add-apt-repository 2>/dev/null", $_, $cmdExit);
        if($cmdExit !== 0){
            mklog(1, "add-apt-repository command not found. Installing software-properties-common");

            if(!linuxcmd::updateApt()){
                mklog(2, "Failed to run apt update, package versions may be out of date, continuing");
            }

            if(!linuxcmd::aptInstall('software-properties-common')){
                mklog(3, "Failed to install software-properties-common");
                return false;
            }
        }

        // Add the ondrej/php PPA
        mklog(1, "Adding ondrej/php apt repository");
        if(linuxcmd::sudo("LC_ALL=C.UTF-8 add-apt-repository ppa:ondrej/php -y") !== 0){
            mklog(3, "Failed to add ondrej/php apt repository");
            return false;
        }

        // Update apt after adding the new repo
        if(!linuxcmd::updateApt(true)){
            mklog(3, "Failed to update apt after adding ondrej/php repository");
            return false;
        }

        return true;
    }

    //Both
    /**
     * Checks weather the extension is loaded, if the extension is not loaded it will try to enable it so it is available after a restart of PHP-CLI.
     *
     * @param string $extension The extension name.
     * @return boolean Weather the extension is enabled.
     */
    public static function ensure(string $extension):bool{
        if(extension_loaded($extension)){
            return true;
        }

        self::setEnabled($extension, true);
        return false;
    }
    /**
     * Which of extensionInfo()'s lists this PHP's are: "Windows", "Linux" (apt distributions such as Ubuntu, PHP from ondrej/php)
     * or "Fedora" (dnf distributions, PHP from their own repositories).
     *
     * @return string "Windows", "Linux" or "Fedora".
     */
    public static function platform():string{
        if(PHP_OS_FAMILY !== 'Linux'){
            return 'Windows';
        }
        return linuxcmd::packageManager() === 'dnf' ? 'Fedora' : 'Linux';
    }
    /**
     * Returns extension info, contains a list of builtin extensions and bundled extensions and install names for extensions where their install name is different to the extension name reported.
     * Access the lists like this: $extensionInfo['builtin'][extensions::platform()] or $extensionInfo['bundled'][extensions::platform()] or $extensionInfo['installnames'][extensions::platform()].
     * The installnames is not a list, it is an array where the keys are the wanted extension name and the values are the extension to install that gets the original name.
     * Contains info for Windows (8.5 ts zip), Linux (Ubuntu 24.04.4 LTS on php8.5 from ondrej/php, last updated on 2026-05-27) and
     * Fedora (Fedora 45 on php 8.5 from Fedora's repositories: builtin is compiled into php, bundled comes with php-cli in php-common, last updated on 2026-12-16).
     * Packages don't need these to use an extension: extensions::ensure() takes the extension's own name on every platform.
     *
     * @return array The array of information about extensions.
     */
    public static function extensionInfo():array{
        return [
            'builtin' => [
                'Fedora' => [
                    'core','date','filter','hash','json','lexbor','libxml','openssl','pcntl','pcre','random','readline','reflection','session','sockets','spl','standard','uri','Zend OPcache','zlib'
                ],
                'Linux' => [
                    'core','date','filter','hash','json','lexbor','libxml','openssl','pcntl','pcre','random','reflection','session','sodium','spl','standard','uri','Zend OPcache','zlib'
                ],
                'Windows' => [
                    'bcmath','calendar','core','ctype','date','dom','filter','hash','iconv','json','lexbor','libxml','mysqlnd','pcre','pdo','phar','random','readline','reflection','session','simplexml','spl','standard','tokenizer','uri','xml','xmlreader','xmlwriter','Zend OPcache','zlib'
                ]
            ],
            'bundled' => [
                'Fedora' => [
                    'bz2','calendar','ctype','curl','exif','fileinfo','ftp','gettext','iconv','phar','tokenizer'
                ],
                'Linux' => [
                    'calendar','ctype','exif','ffi','fileinfo','ftp','gettext','iconv','pdo','phar','posix','readline','shmop','sockets','sysvmsg','sysvsem','sysvshm','tokenizer'
                ],
                'Windows' => [
                    'bz2','com_dotnet','curl','dba','enchant','exif','ffi','fileinfo','ftp','gd','gettext','gmp','intl','ldap','mbstring','mysqli','odbc','openssl','pdo_firebird','pdo_mysql','pdo_odbc','pdo_pgsql','pdo_sqlite','pgsql','shmop','snmp','soap','sockets','sodium','sqlite3','sysvshm','tidy','xsl','zip'
                ]
            ],
            'installnames' => [
                // dnf installs a package by anything it provides, and Fedora's PHP packages provide php-<extension> for each
                // extension in them (php-process provides php-posix, php-xml provides php-dom), so no names are needed.
                'Fedora' => [],
                'Linux' => [
                    'mysqli'     => 'mysql',
                    'pdo_mysql'  => 'mysql',
                    'pdo_odbc'   => 'odbc',
                    'pdo_pgsql'  => 'pgsql',
                    'pdo_sqlite' => 'sqlite3',
                    'pdo_dblib'  => 'sybase',
                    'dom'        => 'xml',
                    'simplexml'  => 'xml',
                    'xmlreader'  => 'xml',
                    'xmlwriter'  => 'xml',
                    'xsl'        => 'xml',
                ],
                'Windows' => []
            ]
        ];
    }
    /**
     * Gets the build info for php, thread safety and vs version.
     *
     * @return array An array with build info, $buildInfo['ts'] will be "nts" or "ts" and $buildInfo['vs'] will be something like "vs17".
     */
    public static function buildInfo():array{
        ob_start();
        phpinfo(INFO_GENERAL);
        $info = ob_get_clean();

        // "PHP Extension Build => API20250925,NTS,VS17"
        if(preg_match('/PHP Extension Build\s*=>\s*API\d+,(\w+),(VS\d+)/i', $info, $m)){
            return [
                'ts'  => strtolower($m[1]),  // "NTS" or "TS"
                'vs'  => strtolower($m[2]),  // "VS17" -> "vs17"
            ];
        }

        mklog(1, "Using fallback build info");

        // fallback
        return [
            'ts' => ZEND_THREAD_SAFE ? 'ts' : 'nts',
            'vs' => 'vs17',
        ];
    }
    /**
     * Checks weather some extensions are loaded.
     *
     * @param array $extensions A list of extension names.
     * @return boolean Weather all the extensions are loaded.
     */
    public static function areLoaded(array $extensions):bool{
        $areLoaded = true;

        foreach($extensions as $extension){
            if(!extension_loaded($extension)){
                $areLoaded = false;
                break;
            }
        }

        return $areLoaded;
    }
    /**
     * Returns the php major and minor version with a dot seperating them.
     *
     * @return string returns PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION.
     */
    public static function phpVersion():string{
        return PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
    }
    /**
     * Enables or disables an extension, uses phpenmod and phpdismod on ubuntu, its ini file in /etc/php.d on Fedora, or edits the php.ini file on windows.
     *
     * @param string $extension The extension name.
     * @param boolean $enabled Weather to enable or disable the extension.
     * @param boolean $allowDownload Weather to allow downloading if enableing and not already installed.
     * @return boolean Weather the operation was successful.
     */
    public static function setEnabled(string $extension, bool $enabled=true, bool $allowDownload=true):bool{
        if(!preg_match('/^[a-z0-9_-]{1,64}$/', $extension)){
            mklog(2, "Invalid extension name $extension");
            return false;
        }

        if(extension_loaded($extension) && $enabled){
            mklog(1, "Extension $extension is already enabled");
            return true;
        }

        if(self::installed($extension)){
            mklog(1, "Enabling extension " . $extension . (function_exists('mklog') ? ", you will need to restart PHP-CLI for the extension to become loaded" : ""));
            if(PHP_OS_FAMILY === 'Linux' && linuxcmd::packageManager() === 'dnf'){
                return self::fedoraSetEnabled($extension, $enabled);
            }
            if(PHP_OS_FAMILY === 'Linux'){
                $exit = linuxcmd::sudo(($enabled ? "phpenmod " : "phpdismod ") . $extension);
                if($exit !== 0){
                    mklog(3, ($enabled ? "phpenmod " : "phpdismod ") . " command reported error code " . $exit);
                    return false;
                }
                return true;
            }
            else{
                return inimgmt::windowsEnableExtension($extension, $enabled);
            }
        }

        if(!$enabled){//extension that is not installed to be disabled
            return true;
        }

        if(!$allowDownload){
            mklog(3, "Extension $extension is not installed and allowDownload is false");
            return false;
        }

        mklog(1, "Installing extension " . $extension);
        if(!self::install($extension)){
            mklog(3, "Failed to install " . $extension);
            return false;
        }

        if(!self::setEnabled($extension, true, false)){
            mklog(3, "Failed to enable " . $extension . " after install");
            return false;
        }

        return true;
    }
    /**
     * Installs an extension using platform specific methods.
     *
     * @param string $extension The name of the extension.
     * @return boolean Weather the extension is now installed.
     */
    public static function install(string $extension):bool{
        if(!preg_match('/^[a-z0-9_-]{1,64}$/', $extension)){
            mklog(2, "Invalid extension name $extension");
            return false;
        }

        $extensionName = $extension;
        $nicknames = self::extensionInfo()['installnames'][self::platform()];
        if(isset($nicknames[$extension])){
            $extensionName = $nicknames[$extension];
        }

        if(PHP_OS_FAMILY === 'Linux' && linuxcmd::packageManager() === 'dnf'){
            // php-<name> is provided by whichever package has the extension, PECL ones are php-pecl-<name>.
            if(!linuxcmd::install("php-" . $extensionName) && !linuxcmd::install("php-pecl-" . $extensionName)){
                mklog(3, "Failed to install php-" . $extensionName . " or php-pecl-" . $extensionName);
                return false;
            }
        }
        elseif(PHP_OS_FAMILY === 'Linux'){
            if(!self::linuxEnsurePhpRepo()){
                mklog(3, "Failed to ensure the ondrej/php apt repository was enabled");
                return false;
            }

            $package = "php" . self::phpVersion() . "-" . $extensionName;
            if(!linuxcmd::aptInstall($package)){
                mklog(3, "Failed to install " . $package);
                return false;
            }
        }
        else{
            if(!self::windowsInstallPeclExtension($extensionName)){
                mklog(3, "Failed to download pecl extension " . $extensionName);
                return false;
            }
        }

        return true;
    }
    /**
     * FEDORA (dnf distributions) - Enables or disables an installed extension. Fedora loads each extension from its own ini file in
     * /etc/php.d (PHP's scan directory), such as 40-zip.ini, which its package puts there. Enabling uncomments its line, or writes a
     * new 40-<name>.ini, disabling comments it out (as Fedora's own packages do), so it can be enabled again. Uses sudo if needed.
     *
     * @param string $extension The extension name.
     * @param boolean $enabled Weather to enable or disable it.
     * @param string|null $scanDir The ini folder, PHP's scan directory if null.
     * @return boolean Weather it worked.
     */
    public static function fedoraSetEnabled(string $extension, bool $enabled, ?string $scanDir=null):bool{
        if(!preg_match('/^[a-z0-9_-]{1,64}$/', $extension)){
            mklog(2, "Invalid extension name $extension");
            return false;
        }
        $scanDir = $scanDir ?? self::iniScanDir();
        if($scanDir === null){
            mklog(3, "PHP has no folder of ini files to enable $extension in");
            return false;
        }

        $files = [];
        foreach(glob(rtrim($scanDir, '/') . '/*.ini') ?: [] as $file){
            if(preg_match('/^(?:\d+-)?' . preg_quote($extension, '/') . '\.ini$/', basename($file)) === 1){
                $files[] = $file;
            }
        }

        if($files === []){
            if(!$enabled){
                return true; // nothing loads it
            }
            $isZend = in_array($extension, ['opcache', 'xdebug'], true);
            $content = "; Enable " . $extension . " extension module (added by PHP-CLI)\n" . ($isZend ? "zend_extension=" : "extension=") . $extension . "\n";
            return self::writeSystemFile(rtrim($scanDir, '/') . '/40-' . $extension . '.ini', $content);
        }

        foreach($files as $file){
            $content = @file_get_contents($file);
            if($content === false){
                mklog(3, "Failed to read $file");
                return false;
            }
            $new = self::fedoraIniEdit($content, $extension, $enabled);
            if($new === null){
                // There is a file for it, but without a line for it, an extension loaded some other way.
                mklog(2, "$file has no line loading $extension, leaving it as it is");
                continue;
            }
            if($new !== $content && !self::writeSystemFile($file, $new)){
                return false;
            }
        }
        return true;
    }
    /**
     * FEDORA - An ini file's contents with the line loading an extension uncommented ($enabled) or commented out.
     *
     * @return string|null The new contents (the same if there is nothing to change), or null if no line loads the extension.
     */
    public static function fedoraIniEdit(string $content, string $extension, bool $enabled):?string{
        $lines = preg_split('/\r?\n/', $content);
        $pattern = '/^(\s*)(;+\s*)?((?:zend_)?extension\s*=\s*["\']?' . preg_quote($extension, '/') . '(?:\.so)?["\']?\s*)$/';
        $found = false;
        foreach($lines as $i => $line){
            if(preg_match($pattern, $line, $m) !== 1){
                continue;
            }
            $found = true;
            $lines[$i] = $m[1] . ($enabled ? "" : ";") . $m[3];
        }
        return $found ? implode("\n", $lines) : null;
    }
    /**
     * The folder PHP reads extra ini files from (/etc/php.d on Fedora), or null if it has none.
     */
    public static function iniScanDir():?string{
        $dir = PHP_CONFIG_FILE_SCAN_DIR;
        // Several folders can be given (":"-separated), the first is PHP's own.
        $dir = explode(PATH_SEPARATOR, (string) $dir)[0];
        return $dir !== '' && is_dir($dir) ? $dir : null;
    }
    /**
     * Writes a file that may need root, such as one in /etc: directly if it can, otherwise through sudo (a temporary file copied into place).
     */
    private static function writeSystemFile(string $path, string $content):bool{
        if((is_file($path) && is_writable($path)) || (!file_exists($path) && is_writable(dirname($path)))){
            if(file_put_contents($path, $content) === false){
                mklog(3, "Failed to write $path");
                return false;
            }
            return true;
        }
        $tmp = tempnam(sys_get_temp_dir(), 'phpcli_ini_');
        if($tmp === false || file_put_contents($tmp, $content) === false){
            mklog(3, "Failed to write a temporary file for $path");
            return false;
        }
        // install makes a new file owned by root (rw-r--r--), which gets its folder's SELinux context.
        $exit = linuxcmd::sudo('install -m 0644 ' . escapeshellarg($tmp) . ' ' . escapeshellarg($path));
        @unlink($tmp);
        if($exit !== 0){
            mklog(3, "Failed to write $path as root (exit code $exit)");
            return false;
        }
        return true;
    }
    /**
     * Checks weather an extension is in stalled.
     *
     * @param string $extension The name of the extension.
     * @return boolean Weather it is installed.
     */
    public static function installed(string $extension):bool{
        if(!preg_match('/^[a-z0-9_-]{1,64}$/', $extension)){
            mklog(2, "Invalid extension name $extension");
            return false;
        }

        $extensionDir = ini_get('extension_dir');
        if(PHP_OS_FAMILY === 'Linux'){
            $extensionFile = $extension . ".so";
        }
        else{
            $extensionFile = "php_" . $extension . ".dll";
        }

        return file_exists($extensionDir . "/" . $extensionFile);
    }
}
/**
 * File management.
 */
class files{
    private static $progressStartTime = 0;
    private static $progressLastTotal = 0;
    private static $progressLocalStartTime = 0;
    private static $progressLocalCurrent = 0;
    private static $progressLastCurrent = 0;

    /**
     * Similar to glob but also recursively calls glob on subfolders too.
     *
     * @param string $base The base path.
     * @param string $pattern The pattern to test for inside.
     * @param integer $flags glob() flags.
     * @return array A list of all the files that were found, this does not include the sub folder names.
     */
    public static function globRecursive(string $base, string $pattern, int $flags=0):array{
        mklog(0, "Recursivly globbing folder " . $base);

        $flags = $flags & ~GLOB_NOCHECK;
        
        if (substr($base, -1) !== DIRECTORY_SEPARATOR) {
            $base .= DIRECTORY_SEPARATOR;
        }
    
        $files = glob($base.$pattern, $flags);
        if (!is_array($files)) {
            $files = [];
        }
    
        $dirs = glob($base.'*', GLOB_ONLYDIR|GLOB_NOSORT|GLOB_MARK);
        if (!is_array($dirs)) {
            return $files;
        }
        
        foreach ($dirs as $dir) {
            $dirFiles = self::globRecursive($dir, $pattern, $flags);
            $files = array_merge($files, $dirFiles);
        }
    
        return $files;
    }
    /**
     * Makes sure a folder exists by creating it if it doesnt exist.
     *
     * @param string $dir The folder to check.
     * @return boolean True if the folder already existed or exists now, false on failure.
     */
    public static function ensureFolder(string $dir):bool{
        if(is_dir($dir)){
            return true;
        }
        elseif(is_file($dir)){
            return false;
        }
        else{
            return self::mkFolder($dir);
        }
    }
    /**
     * Creates a folder.
     *
     * @param string $path The path of the folder to create, the folders parent does not need to exist to create it.
     * @return boolean Indicates success.
     */
    public static function mkFolder(string $path):bool{
        if(empty($path)){
            return false;
        }

        if(is_dir($path)){
            mklog(2, 'Failed to create directory ' . $path . ' as it already exists');
            return false;
        }
        if(is_file($path)){
            mklog(2, 'Failed to create directory ' . $path . ' as a file exists with the same name');
        }

        mklog(0, "Creating directory " . $path);

        return mkdir($path, 0777, true);
    }
    /**
     * Creates a file, the parent directory does not need to exist to create the file.
     *
     * @param string $path The path of the file.
     * @param string $data The data to put into the file.
     * @param string $fopenMode What mode fopen should use.
     * @param boolean $overwrite Weather to overwrite any existing file.
     * @return boolean Indicates success.
     */
    public static function mkFile(string $path, string $data, string $fopenMode="w", bool $overwrite=true):bool{
        if(empty($path)){
            mklog(2, 'Cannot create a file with empty path');
            return false;
        }

        if(!in_array($fopenMode, ['w', 'wb', 'a', 'ab', 'x', 'xb', 'c', 'cb'])){
            mklog(2, 'Invalid fopen mode: ' . $fopenMode);
            return false;
        }

        if(!$overwrite && is_file($path)){
            mklog(2, 'Cannot create file ' . $path . ' as it already exists and overwrite is set to false');
            return false;
        }

        $dir = self::getFileDir($path);
        if(!empty($dir) && !is_dir($dir)){
            if(!self::mkFolder($dir)){
                mklog(2, 'Failed to create ' . $dir . ' directory when creating file');
                return false;
            }
        }

        mklog(0, 'Opening file ' . $path . ' with fopen mode ' . $fopenMode);

        $stream = fopen($path, $fopenMode);
        if(!$stream){
            mklog(2, 'Failed to open file ' . $path . ' with mode ' . $fopenMode);
            return false;
        }

        $return = true;
        $length = strlen($data);
        $bytes = fwrite($stream, $data);
        if($bytes === false){
            mklog(2, 'Failed to write data to file ' . $path);
            $return = false;
        }
        elseif($bytes !== $length){
            mklog(2, 'Failed to write correct amount of data to file ' . $path . ' (' . $bytes . ' out of ' . $length . ' bytes)');
            $return = false;
        }

        if(fclose($stream)){
            mklog(0, 'Closed file ' . $path);
        }
        else{
            mklog(2, 'Failed to close/save file ' . $path);
            $return = false;
        }
        
        return $return;
    }
    /**
     * Deletes a folder and everything in it. Links are removed without following them, so nothing outside the folder is touched.
     *
     * @param string $path The folder to delete.
     * @return boolean Whether the folder is gone (or never existed).
     */
    public static function deleteFolder(string $path):bool{
        if(!file_exists($path) && !is_link($path)){
            return true;
        }
        if(!is_dir($path)){
            mklog(2, "Not deleting $path: it is a file, not a folder");
            return false;
        }
        // A link to a folder: remove just the link, never what it points to. Folder links need unlink on Linux and rmdir on Windows.
        if(is_link($path)){
            if(@unlink($path) || @rmdir($path)){
                return true;
            }
            mklog(2, "Failed to delete link $path");
            return false;
        }

        $windows = PHP_OS_FAMILY === 'Windows';
        try{
            $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach($items as $item){
                $itemPath = $item->getPathname();
                if($windows){
                    @chmod($itemPath, 0777); // clears the read-only flag, which stops Windows deleting a file
                }
                $ok = ($item->isDir() && !$item->isLink()) ? @rmdir($itemPath) : (@unlink($itemPath) || @rmdir($itemPath));
                if(!$ok){
                    mklog(2, "Failed to delete $itemPath");
                    return false;
                }
            }
        }
        catch(UnexpectedValueException $e){
            // A folder inside couldn't be opened, e.g. access denied.
            mklog(2, "Failed to delete $path: " . $e->getMessage());
            return false;
        }

        if($windows){
            @chmod($path, 0777);
        }
        if(!@rmdir($path)){
            mklog(2, "Failed to delete $path");
            return false;
        }
        return true;
    }
    /**
     * @deprecated
     * Use dirname instead.
     *
     * @param string $path The full file path.
     * @return string The path without the last name.
     */
    public static function getFileDir(string $path):string{
        return dirname($path);
    }
    /**
     * @deprecated
     * Use basename instead.
     *
     * @param string $path
     * @return string
     */
    public static function getFileName(string $path):string{
        return basename($path);
    }
    /**
     * Copies a file from one place to another.
     *
     * @param string $pathFrom The source file.
     * @param string $pathTo The destination file, the destination file's folder will be created if it doesnt already exist.
     * @param boolean $showProgress Weather to show a progress bar, this changes the copy from copy() to many fread and fwrites.
     * @return boolean Indicates success.
     */
    public static function copyFile(string $pathFrom, string $pathTo, bool $showProgress=false):bool{
        mklog(($showProgress ? 1 : 0), 'Copying file ' . $pathFrom . ' to ' . $pathTo . ($showProgress ? " in chunks mode" : ""));

        if(!is_file($pathFrom)){
            mklog(2, 'Cannot copy from nonexistant source ' . $pathFrom);
            return false;
        }

        if(is_file($pathTo)){
            mklog(2, 'The destination file already exists ' . $pathTo);
            return false;
        }

        $dir = dirname($pathTo);
        if(!empty($dir) && !is_dir($dir)){
            if(!self::mkFolder($dir)){
                mklog(2, 'Failed to create folder for destination file ' . $dir);
                return false;
            }
        }

        if($showProgress){
            $totalBytes = filesize($pathFrom);
            if($totalBytes === false){
                mklog(2, 'Failed to get size of file');
                return false;
            }

            $in = fopen($pathFrom, 'rb');
            if(!$in){
                mklog(2, 'Failed to open source stream');
                return false;
            }

            $out = fopen($pathTo, 'wb');
            if(!$out){
                mklog(2, 'Failed to open source stream');
                @fclose($in);
                return false;
            }

            $bytesCopied = 0;
            $lastProgressUpdate = 0;
            while(!feof($in)){
                $chunk = fread($in, 1024*1024);
                if($chunk === ''){
                    break; // end of file
                }
                if($chunk === false || fwrite($out, $chunk) !== strlen($chunk)){

                    mklog(2, ($chunk === false ? 'Failed to read chunk from source file' : 'Failed to write chunk to destination file'));

                    if(!fclose($in)){
                        mklog(2, 'Failed to close input file');
                    }
                    
                    @fclose($out);
                    @unlink($pathTo);
                    return false;
                }

                $bytesCopied += strlen($chunk);
                
                $currentTime = microtime(true);
                if($currentTime - $lastProgressUpdate < 0.1){
                    continue;
                }
                $lastProgressUpdate = $currentTime;
                echo self::progressTracker($totalBytes, $bytesCopied);
            }

            if($bytesCopied !== $totalBytes){
                mklog(2, 'Failed to copy all bytes, ' . $bytesCopied . ' of ' . $totalBytes . ' (the file may have changed while it was copied)');
                @fclose($in);
                @fclose($out);
                @unlink($pathTo);
                return false;
            }

            if(!fclose($in)){
                mklog(2, 'Failed to close input file');
            }
            if(!fclose($out)){
                mklog(2, 'Failed to close output file');
            }

            return true;
        }
        else{
            return copy($pathFrom, $pathTo);
        }
    }
    /**
     * Makes all slashes backslashes and adds quotes if enabled and needed.
     *
     * @param string $path The path to be made valid for a windows command.
     * @param boolean $addquotes Weather to add quotes if needed.
     * @return string The converted path.
     */
    public static function validatePath(string $path, bool $addquotes=false):string{
        $path = PHP_OS_FAMILY === 'Linux' ? str_replace("\\","/",$path) : str_replace("/","\\",$path);
        return $addquotes ? escapeshellarg($path) : $path;
    }
    /**
     * @deprecated
     * Use pathinfo($fileName, PATHINFO_EXTENSION) instead.
     * Gets the extension from the last .xyz part of a path.
     *
     * @param string $fileName The path or name of the file.
     * @return string The extension of the file.
     */
    public static function getFileExtension(string $fileName):string{
        return pathinfo($fileName, PATHINFO_EXTENSION);
    }
    /**
     * Returns an array which has lowercase file extensions as keys and mime types as values.
     *
     * @return array
     */
    public static function fileExtensionMimeTypes():array{
        return [
            "bmp"   => "image/bmp",
            "gif"   => "image/gif",
            "ico"   => "image/vnd.microsoft.icon",
            "jpeg"  => "image/jpeg",
            "jpg"   => "image/jpeg",
            "png"   => "image/png",
            "svg"   => "image/svg+xml",
            "tiff"  => "image/tiff",
            "tif"   => "image/tiff",
            "webp"  => "image/webp",

            "css"   => "text/css",
            "csv"   => "text/csv",
            "ics"   => "text/calendar",
            "html"  => "text/html",
            "java"  => "text/x-java-source,java",
            "js"    => "text/javascript",
            "txt"   => "text/plain",

            "aac"   => "audio/x-aac",
            "m3u"   => "audio/x-mpegurl",
            "midi"  => "audio/midi",
            "mid"   => "audio/midi",
            "mp3"   => "audio/mp3",
            "mp4a"  => "audio/mp4",
            "oga"   => "audio/ogg",
            "ogg"   => "audio/ogg",
            "opus"  => "audio/opus",
            "wav"   => "audio/x-wav",
            "weba"  => "audio/webm",

            "3gp"   => "video/3gpp",
            "3g2"   => "video/3gpp2",
            "avi"   => "video/x-msvideo",
            "flv"   => "video/x-flv",
            "h264"  => "video/h264",
            "jpgv"  => "video/jpeg",
            "m4v"   => "video/x-m4v",
            "mxu"   => "video/vnd.mpegurl",
            "mpeg"  => "video/mpeg",
            "mp4"   => "video/mp4",
            "ogv"   => "video/ogg",
            "webm"  => "video/webm",

            "7z"    => "application/x-7z-compressed",
            "apk"   => "application/vnd.android.package-archive",
            "bin"   => "application/octet-stream",
            "bz"    => "application/x-bzip",
            "bz2"   => "application/x-bzip2",
            "cab"   => "application/vnd.ms-cab-compressed",
            "class" => "application/java-vm",
            "csh"   => "application/x-csh",
            "deb"   => "application/x-debian-package",
            "doc"   => "application/msword",
            "docx"  => "application/vnd.openxmlformats-officedocument.wordprocessingml.document",
            "eot"   => "application/vnd.ms-fontobject",
            "epub"  => "application/epub+zip",
            "exe"   => "application/x-msdownload",
            "gz"    => "application/gzip",
            "jar"   => "application/java-archive",
            "json"  => "application/json",
            "mpkg"  => "application/vnd.apple.installer+xml",
            "odp"   => "application/vnd.oasis.opendocument.presentation",
            "ods"   => "application/vnd.oasis.opendocument.spreadsheet",
            "odt"   => "application/vnd.oasis.opendocument.text",
            "pdf"   => "application/pdf",
            "ppt"   => "application/vnd.ms-powerpoint",
            "pptx"  => "application/vnd.openxmlformats-officedocument.presentationml.presentation",
            "pub"   => "application/x-mspublisher",
            "rar"   => "application/x-rar-compressed",
            "sh"    => "application/x-sh",
            "swf"   => "application/x-shockwave-flash",
            "tar"   => "application/x-tar",
            "vsd"   => "application/vnd.visio",
            "xhtml" => "application/xhtml+xml",
            "xls"   => "application/vnd.ms-excel",
            "xlsx"  => "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",
            "xml"   => "application/xml",
            "xul"   => "application/vnd.mozilla.xul+xml",
            "zip"   => "application/zip",
        ];
    }
    /**
     * Converts a number of bytes into a string with an appropriate unit.
     *
     * @param integer $bytes The number of bytes.
     * @return string The formatted string.
     */
    public static function formatBytes(int $bytes):string{
        $digits = strlen(round($bytes));
        $unit = "B ";

        if($digits > 12){
            $bytes = $bytes / (1024**4);
            $unit = "TB";
        }
        elseif($digits > 9){
            $bytes = $bytes / (1024**3);
            $unit = "GB";
        }
        elseif($digits > 6){
            $bytes = $bytes / (1024**2);
            $unit = "MB";
        }
        elseif($digits > 3){
            $bytes = $bytes / 1024;
            $unit = "KB";
        }

        if(intval($bytes) < 10){
            return round($bytes, 1) . $unit;
        }
        else{
            return round($bytes) . $unit;
        }
    }
    /**
     * Makes a string that is a probress bar that can be printed to the command line.
     *
     * @param float $precentage The current percentage the bar should show.
     * @param integer $barWidth The number of characters the bar should be made of.
     * @param integer $totalBytes The total number of bytes, 0 to not show total.
     * @param integer $bytesPerSecond The current speed to show, 0 to not show speed.
     * @param integer $secondsLeft The number of seconds left, 0 to not show time left.
     * @return string The progress bar string.
     */
    public static function progressBar(float $precentage, int $barWidth=30, int $totalBytes=0, int $bytesPerSecond=0, int $secondsLeft=0):string{
        if($precentage > 100 || $precentage < 0 || $barWidth < 1 || $barWidth > 90){
            return "";
        }

        $barFilled = intval(floor(($precentage/100)*$barWidth));

        $string = "[" . str_repeat("#",$barFilled) . str_repeat(" ",$barWidth - $barFilled) . "] ";
        $string .= $precentage . "% ";

        if($totalBytes){
            $string .= files::formatBytes($totalBytes) . " ";
        }
        if($bytesPerSecond){
            $string .= files::formatBytes($bytesPerSecond) . "/s ";
        }
        if($secondsLeft){
            $string .= gmdate("H:i:s", $secondsLeft) . " ";
        }

        return $string . "  \r";
    }
    /**
     * Repeatedly call this function and it will return a progress bar with calculated time left and speed.
     *
     * @param integer $total The total number of bytes in the operation.
     * @param integer $current The current number of bytes done.
     * @param integer $barWidth The width of the bar part.
     * @param boolean $showTotal Weather to show the total number of bytes.
     * @param boolean $showSpeed Weather to calculate the speed of current bytes change between calls.
     * @param boolean $showEta Weather to calculate the time left between calls.
     * @return string The current state of the progress bar.
     */
    public static function progressTracker(int $total, int $current, int $barWidth=30, bool $showTotal=true, bool $showSpeed=true, bool $showEta=true):string{
        if($total < 1 || $current < 0 || $current > $total || $barWidth > 90){
            return "";
        }
        
        if(self::$progressLastTotal !== $total || $current < self::$progressLastCurrent){
            //Reset if total changes, or if it went backwards (another file of the same size)
            self::$progressStartTime = microtime(true);
            self::$progressLastTotal = $total;
            self::$progressLocalStartTime = self::$progressStartTime;
            //Speed is measured from now on, bytes done before this call aren't counted against this call's time
            self::$progressLocalCurrent = 0;
            self::$progressLastCurrent = $current;
        }

        $precentage = round(($current / $total) * 100);

        if($showSpeed){
            $currentDifference = $current - self::$progressLastCurrent;
            self::$progressLocalCurrent += $currentDifference;
            $timeDiff = microtime(true) - self::$progressLocalStartTime;
            //Straight after a reset no time may have passed, which was a division by zero
            $bytesPerSecond = $timeDiff > 0 ? (int) round(self::$progressLocalCurrent / $timeDiff) : 0;

            if($timeDiff > 10){
                self::$progressLocalCurrent = 0;
                self::$progressLocalStartTime = microtime(true);
            }
        }
        else{
            $bytesPerSecond = 0;
        }

        if($showEta && $bytesPerSecond){
            $eta = round(($total - $current) / $bytesPerSecond);
        }
        else{
            $eta = 0;
        }

        self::$progressLastCurrent = $current;

        return files::progressBar($precentage, $barWidth, ($showTotal ? $total : 0), $bytesPerSecond, $eta);
    }
}
/**
 * php.ini management.
 */
class inimgmt{
    /**
     * Gets a list of hard coded php.ini settings when in the cli sapi. Last updated on php 8.5.
     *
     * @return array
     */
    public static function cliHardCoded():array{
        return [
            'html_errors',
            'implicit_flush',
            'max_execution_time',
            'memory_limit',
            'register_argc_argv',
            'output_buffering',
            'max_input_time',
        ];
    }
    /**
     * Goes over a list of lines and replaces the first line that starts with a specific string.
     *
     * @param array $lines The list of lines.
     * @param string $starting What the line to replace starts with.
     * @param string $replacement What to replace the line with.
     * @return boolean Weather a line was found and replaced.
     */
    public static function replaceLineBeginingWith(array &$lines, string $starting, string $replacement):bool{
        $count = strlen($starting);
        $somethingHappened = false;
        foreach($lines as $index => $line){
            $line = trim($line);
            if(empty($line)){
                continue;
            }

            if(substr($line,0,$count) === $starting){
                $lines[$index] = $replacement . "\n";
                $somethingHappened = true;
                break;
            }
        }

        return $somethingHappened;
    }
    /**
     * Checks weather some php.ini settings match expected values.
     *
     * @param array $expected The expected values, the keys are ini_get names and the values are compared to ini_get return.
     * @return boolean Weather all the specified settings match.
     */
    public static function doesSettingsMatch(array $expected):bool{
        $allMatch = true;
        $cliHardCoded = inimgmt::cliHardCoded();

        foreach($expected as $settingName => $settingValue){
            if(in_array($settingName, $cliHardCoded)){
                continue;
            }

            $iniSetting = ini_get($settingName);

            if($iniSetting !== $settingValue){
                $allMatch = false;
                break;
            }
        }

        return $allMatch;
    }
    /**
     * Gets the loaded php.ini file, and checks existance.
     *
     * @return string|null The path on success or null on failure.
     */
    public static function iniPath():?string{
        $iniPath = php_ini_loaded_file();
        if(!is_string($iniPath) || !file_exists($iniPath)){
            return null;
        }
        return $iniPath;
    }
    /**
     * Backs up the loaded php.ini.
     *
     * @return boolean Weather the backup was successful.
     */
    public static function backupIni():bool{
        $iniPath = self::iniPath();
        if(!$iniPath){
            return false;
        }

        $backupPath = $iniPath . date('.Y-m-d_H-i-s') . '.bak';

        return copy($iniPath, $backupPath);
    }
    /**
     * Reads the current php.ini using file() and returns the lines in a list.
     *
     * @param boolean $checkWriteable Weather to check if the file is writable.
     * @return array|null The lines on success or null on failure.
     */
    public static function loadIni(bool $checkWriteable=true):?array{
        $path = self::iniPath();
        if(!$path){
            return null;
        }

        if($checkWriteable && !is_writable($path)){
            return null;
        }

        $lines = file($path);
        if(!is_array($lines)){
            return null;
        }

        return $lines;
    }
    /**
     * Sets php.ini settings given a list of lines.
     *
     * @param array $lines The list of lines that represents a php.ini.
     * @param array $settings An array where the keys are setting names and values are setting values, the values will need to be escaped before passing here.
     * @return boolean Weather all the settings could be set.
     */
    public static function setSettingsOnLines(array &$lines, array $settings):bool{
        $success = true;
        foreach($settings as $settingName => $settingValue){
            $replacement = $settingName . " = " . $settingValue;
            if(!self::replaceLineBeginingWith($lines, $settingName, $replacement)){
                if(!self::replaceLineBeginingWith($lines, ';' . $settingName, $replacement)){
                    $success = false;
                }
            }
        }
        return $success;
    }
    /**
     * Should only be used on windows - Edits the loaded php.ini to enable or disable extensions.
     *
     * @param string $extension The extension name.
     * @param boolean $enabled Weather to enable or disable the extension.
     * @param boolean $backupIni Weather to create a backup of the php.ini before editing.
     * @return boolean Weather the edit was successful.
     */
    public static function windowsEnableExtension(string $extension, bool $enabled, bool $backupIni=true):bool{
        if(!preg_match('/^[a-z0-9_-]{1,64}$/', $extension)){
            mklog(2, "Invalid extension name $extension");
            return false;
        }

        if(extension_loaded($extension) && $enabled){
            mklog(1, "Extension $extension is already enabled");
            return true;
        }

        $lines = self::loadIni();
        if(!$lines){
            mklog(2,"Failed to load php.ini");
            return false;
        }

        $extensionLine = "extension=" . $extension;
        $extensionLineIndex = null;
        foreach($lines as $index => $line){
            if(str_contains(str_replace(" ", "", $line), $extensionLine)){
                $extensionLineIndex = $index;
                break;
            }
        }

        if($extensionLineIndex === null){
            $lastExtensionIndex = count($lines)-1;
            foreach($lines as $index => $line){
                if(str_contains($line, "extension=")){
                    $lastExtensionIndex = $index;
                }
            }

            array_splice($lines, $lastExtensionIndex, 0, ["\n"]);//Adds empty line for new extension line
            $extensionLineIndex = $lastExtensionIndex +1;
        }

        $lines[$extensionLineIndex] = ($enabled ? "" : ";") . $extensionLine . "\n";

        return self::saveIni($lines, $backupIni);
    }
    /**
     * Set php.ini settings.
     *
     * @param array $settings An array of settings, the keys are setting names and the values are setting values, the values need to be escaped before passing here.
     * @return boolean Weather the setting changes were successful.
     */
    public static function setIniSettings(array $settings):bool{
        $lines = self::loadIni();
        if(!$lines){
            mklog(3, "Failed to load php.ini");
            return false;
        }

        if(!self::setSettingsOnLines($lines, $settings)){
            mklog(3, "Failed to set ini settings");
            return false;
        }

        if(!self::saveIni($lines)){
            mklog(3, "Failed to save php.ini");
            return false;
        }

        return true;
    }
    /**
     * Saves lines to the current php.ini.
     *
     * @param array $lines The lines to replace the php.ini file with.
     * @param boolean $backup Weather to create a backup of the php.ini before editing.
     * @return boolean Weather the operation was successful.
     */
    public static function saveIni(array $lines, bool $backup=true):bool{
        if($backup){
            if(!self::backupIni()){
                mklog(3, "Failed to create backup of php.ini before modification");
                return false;
            }
        }

        $path = self::iniPath();
        if(!$path){
            return false;
        }

        return file_put_contents($path, $lines) !== false;
    }
}
/**
 * Finds out if PHP-CLI was started with adminstrative privileges. (Ubuntu + Windows)
 */
class is_admin{
    private static ?bool $state = null;
    
    /**
     * Checks weather the PHP-CLI process is running as an admin. Only checks on the first call, further calls get a cached result.
     *
     * @return boolean Weather the process was run as admin or not.
     */
    public static function check():bool{
        if(!is_bool(self::$state)){
            mklog(0,"Checking for Administrator privilages");

            if(PHP_OS_FAMILY === 'Linux'){
                // posix isn't always there before updateini.php has installed it (Fedora has it in php-process)
                self::$state = function_exists('posix_geteuid') ? posix_geteuid() === 0 : trim((string) shell_exec('id -u 2>/dev/null')) === '0';
            }
            else{
                exec("net session >nul 2>&1", $_, $resultCode);
                self::$state = ($resultCode === 0);
            }
        }

        return self::$state;
    }
    /**
     * Cleares the check() cache and calls check again then returns its new value.
     *
     * @return boolean Weather the process was run as admin or not.
     */
    public static function refresh():bool{
        self::$state = null;
        return self::check();
    }
}
/**
 * Read and write json files.
 */
class json{
    private static $readCache = [];

    /**
     * Adds a value to an array inside a json file, this does not work with nested arrays.
     *
     * @param string $path The path to the json file.
     * @param integer|string $entryKey The new key to add to the json file.
     * @param mixed $entryValue The new value to put with the key.
     * @param boolean $addToTop Weather to add it before the existing data or after.
     * @return boolean Indicates success.
     */
    public static function addToFile(string $path, int|string $entryKey, mixed $entryValue, bool $addToTop=false):bool{
        $existing = self::readFile($path);
        $new = [];
        if($addToTop){
            $new[$entryKey] = $entryValue;
        }
        foreach($existing as $key => $value){
            $new[$key] = $value;
        }
        if(!$addToTop){
            $new[$entryKey] = $entryValue;
        }
        return self::writeFile($path,$new,true);
    }
    /**
     * Reads a json file and returns the decoded values.
     *
     * @param string $path The path to the json file.
     * @param boolean $createIfNonexistant Weather to create the file if it does not exist.
     * @param mixed $expectedValue The default value to return and put into the file if it doesnt already exist.
     * @return mixed The value stored in the json file or the default value.
     */
    public static function readFile(string $path, bool $createIfNonexistant=false, mixed $expectedValue=[]):mixed{
        global $arguments; //json-read-cache-timeout
        if(!is_int($arguments['json-read-cache-timeout'])){
            $arguments['json-read-cache-timeout'] = 1;
        }
        if(!is_int($arguments['json-url-read-cache-timeout'])){
            $arguments['json-url-read-cache-timeout'] = 5;
        }

        $url = strtolower(substr($path,0,4)) === "http";
        $timeout = $url ? $arguments['json-url-read-cache-timeout'] : $arguments['json-read-cache-timeout'];

        if(isset(self::$readCache[$path]) && microtime(true) - self::$readCache[$path]['lasttime'] < $timeout){
            mklog(0, 'Reading from cached ' . ($url ? 'URL ' : 'file ') . $path);
            return self::$readCache[$path]['contents'];
        }

        mklog(0, 'Reading from ' . ($url ? 'URL ' : 'file ') . $path);

        if($url){
            if(!extension_loaded("openssl")){
                mklog(2, 'Cannot open urls unless openssl is enabled');
                return false;
            }

            $context = stream_context_create(["http" => ["header" => "User-Agent: " . downloader::userAgent() . "\r\n"]]);
            $json = @file_get_contents($path, false, $context);
        }
        else{
            if(is_file($path)){
                $json = @file_get_contents($path);
            }
            else{
                if($createIfNonexistant){
                    if(!txtrw::mktxt($path, json_encode($expectedValue, JSON_PRETTY_PRINT))){
                        mklog(2, 'Failed to create file while reading file ' . $path);
                    }
                    return $expectedValue;
                }
                else{
                    mklog(2, "Attempt made to read from nonexistant file " . $path);
                    return false;
                }
            }
        }

        if(!is_string($json)){
            mklog(2, 'Failed to read from ' . $path);
            return false;
        }

        $decoded = json_decode($json, true);

        if($decoded === NULL){
            mklog(2, 'Failed to decode json in file ' . $path);
            return false;
        }

        self::$readCache[$path]['lasttime'] = microtime(true);
        self::$readCache[$path]['contents'] = $decoded;

        return $decoded;
    }
    /**
     * Writes a value into a json file.
     *
     * @param string $path The path to the json file.
     * @param mixed $value The value to but into the json file.
     * @param boolean $overwrite Weather to overwrite any existing file.
     * @return boolean Indicates success.
     */
    public static function writeFile(string $path, mixed $value, bool $overwrite=false):bool{
        mklog(0, 'Writing to file ' . $path);

        $json = json_encode($value, JSON_PRETTY_PRINT);
        if($json === false){
            return false;
        }

        if(!files::mkFile($path, $json, "w", $overwrite)){
            mklog(2, 'Failed to write to file ' . $path);
            return false;
        }

        self::$readCache[$path]['lasttime'] = microtime(true);
        self::$readCache[$path]['contents'] = $value;

        return true;
    }
}
/**
 * Functions specifically for Linux. Installing system packages works on apt distributions (Ubuntu, Debian, Mint...)
 * and dnf ones (Fedora, RHEL-like) through install(), isInstalled() and updatePackageLists(), which pick the package manager.
 */
class linuxcmd{
    /**
     * @var integer The timestamp of the last apt update.
     */
    private static $lastAptUpdate = 0;
    /**
     * @var integer The timestamp of the last dnf metadata refresh.
     */
    private static $lastDnfUpdate = 0;
    /**
     * @var string|false|null The package manager, see packageManager(). Null until looked for, false if there is none.
     */
    private static $packageManager = null;

    /**
     * The system's package manager: "apt" (Ubuntu, Debian, Mint...) or "dnf" (Fedora, RHEL-like), or null if neither is there.
     * The distribution decides when it has both, otherwise whichever is installed.
     *
     * @return string|null "apt", "dnf" or null.
     */
    public static function packageManager():?string{
        if(self::$packageManager === null){
            self::$packageManager = false;
            if(PHP_OS_FAMILY === 'Linux'){
                $info = sysenv::info();
                $family = array_merge([(string) $info['distro']], $info['distro_like']);
                $hasApt = cmd::which('apt-get') !== null;
                $hasDnf = cmd::which('dnf') !== null;
                $dnfFirst = array_intersect($family, ['fedora', 'rhel', 'centos', 'rocky', 'almalinux', 'nobara', 'ultramarine']) !== [];
                if($hasDnf && ($dnfFirst || !$hasApt)){
                    self::$packageManager = 'dnf';
                }
                elseif($hasApt){
                    self::$packageManager = 'apt';
                }
            }
        }
        return self::$packageManager === false ? null : self::$packageManager;
    }
    /**
     * Installs system packages with the package manager (apt or dnf), as root (sudo asks for a password if it needs one).
     * Package names often differ between distributions, so they can be given for each package manager.
     *
     * Examples:
     *   linuxcmd::install('unzip')
     *   linuxcmd::install(['curl', 'unzip'])
     *   linuxcmd::install(['apt' => 'p7zip-full', 'dnf' => '7zip'])
     *   linuxcmd::install(['apt' => ['openjdk-21-jre-headless'], 'dnf' => ['java-21-openjdk-headless']])
     *
     * On dnf a name can be anything a package provides, such as "php-posix" (which is in php-process).
     *
     * @param string|array $packages A package name, a list of them, or an array of them for each package manager ("apt", "dnf").
     * @return boolean Whether they are all installed now. False if this package manager has none given, or there is no package manager.
     */
    public static function install(string|array $packages):bool{
        $manager = self::packageManager();
        if($manager === null){
            mklog(3, "No package manager found (apt or dnf), please install " . (is_string($packages) ? $packages : json_encode($packages)) . " with your package manager");
            return false;
        }
        $list = self::packagesFor($packages, $manager);
        if($list === null){
            mklog(3, "No package given for " . $manager);
            return false;
        }
        foreach($list as $package){
            if(!preg_match('/^[A-Za-z0-9][A-Za-z0-9._+:()-]*$/', $package)){
                mklog(3, "Invalid package name " . $package);
                return false;
            }
        }
        $quoted = implode(' ', array_map('escapeshellarg', $list));

        if($manager === 'apt'){
            $command = 'DEBIAN_FRONTEND=noninteractive apt-get install -y -qq ' . $quoted;
            if(self::sudo($command) === 0){
                return true;
            }
            // Package lists can be stale or missing (fresh installs, containers), refresh and retry once.
            return self::updatePackageLists(true) && self::sudo($command) === 0;
        }

        mklog(1, "Installing " . implode(', ', $list) . " with dnf");
        if(self::sudo('dnf install -y -q ' . $quoted) === 0){
            return true;
        }
        // Retry once with fresh metadata, for packages newer than the cached lists.
        return self::sudo('dnf install -y -q --refresh ' . $quoted) === 0;
    }
    /**
     * Checks if a system package is installed, with dpkg on apt systems and rpm on dnf ones.
     * On dnf systems it is also true when an installed package provides the name (e.g. "php-posix", provided by php-process).
     *
     * @param string|array $package A package name, or an array of names for each package manager ("apt", "dnf"), as for install(). With a list, all of them.
     * @return boolean Whether it is installed.
     */
    public static function isInstalled(string|array $package):bool{
        $manager = self::packageManager();
        $list = $manager === null ? null : self::packagesFor($package, $manager);
        if($list === null || $list === []){
            return false;
        }
        foreach($list as $name){
            if($manager === 'apt'){
                if(!self::isAptPackageInstalled($name)){
                    return false;
                }
                continue;
            }
            exec('rpm -q --whatprovides ' . escapeshellarg($name) . ' >/dev/null 2>&1', $_, $exitCode);
            if($exitCode !== 0){
                return false;
            }
        }
        return true;
    }
    /**
     * Refreshes the package manager's package lists (apt update, or dnf makecache), at most once an hour unless told to.
     *
     * @param boolean $ignoreTimeout Whether to do it even if it was done in the last hour.
     * @return boolean Whether it worked, or was done in the last hour.
     */
    public static function updatePackageLists(bool $ignoreTimeout=false):bool{
        $manager = self::packageManager();
        if($manager === 'apt'){
            return self::updateApt($ignoreTimeout);
        }
        if($manager !== 'dnf'){
            return false;
        }
        if(!$ignoreTimeout && (time() - self::$lastDnfUpdate) < 3600){
            return true;
        }
        mklog(1, "Refreshing dnf metadata");
        if(self::sudo('dnf makecache -q --refresh') === 0){
            self::$lastDnfUpdate = time();
            return true;
        }
        return false;
    }
    /**
     * The package names for one package manager from what install() and isInstalled() are given, or null if none are given for it.
     */
    private static function packagesFor(string|array $packages, string $manager):?array{
        if(is_string($packages)){
            return [$packages];
        }
        if(array_key_exists('apt', $packages) || array_key_exists('dnf', $packages)){
            $packages = $packages[$manager] ?? null;
            if($packages === null){
                return null;
            }
            $packages = is_array($packages) ? $packages : [$packages];
        }
        $list = array_values(array_filter(array_map('strval', $packages), fn($name) => $name !== ''));
        return $list === [] ? null : $list;
    }

    /**
     * Runs a command under sudo if not root.
     *
     * @param string $command The command to be passed to sudo.
     * @return integer The exit code of the command.
     */
    public static function sudo(string $command):int{
        if(!is_admin::check()){
            if(cmd::which('sudo') === null){
                mklog(3, "Root access is needed but sudo is not installed");
                return 127;
            }
            $command = 'sudo ' . $command;
        }
        $process = proc_open($command, [0 => STDIN, 1 => ['file','/dev/null','w'], 2 => ['file','/dev/null','w']], $pipes);
        return is_resource($process) ? proc_close($process) : 1;
    }
    /**
     * Checks if an apt package is installed. For any distribution use isInstalled().
     *
     * @param string $package The package name.
     * @return boolean Weather the package is installed.
     */
    public static function isAptPackageInstalled(string $package):bool{
        // dpkg-query -W alone succeeds for any package dpkg knows about, including removed ones (status "rc"), so check for "ii" (installed).
        exec('dpkg-query -W -f ' . escapeshellarg('${db:Status-Abbrev}') . ' ' . escapeshellarg($package) . ' 2>/dev/null', $output, $exitCode);
        return $exitCode === 0 && str_starts_with($output[0] ?? '', 'ii');
    }
    /**
     * Makes a command callable by linking it into /usr/local/bin, which is on PATH for every user, shell and sudo.
     *
     * @param string $target The full path of the executable.
     * @param string $name The command name to link it as.
     * @return boolean Whether the link exists now.
     */
    public static function linkToPath(string $target, string $name):bool{
        if(!preg_match('/^[\w.+-]+$/', $name)){
            mklog(3, "Invalid command name $name");
            return false;
        }

        $link = '/usr/local/bin/' . $name;
        if(is_link($link) && readlink($link) === $target){
            return true;
        }
        if(file_exists($link) || is_link($link)){
            mklog(3, "Cannot link $name: $link already exists");
            return false;
        }

        if(self::sudo('ln -s ' . escapeshellarg($target) . ' ' . escapeshellarg($link)) !== 0){
            mklog(3, "Failed to create $link");
            return false;
        }
        return true;
    }
    /**
     * Attempt to install an apt package. For any distribution use install(), which also takes names for each package manager.
     * @param string $package The name of the package.
     * @return bool Weather the install was a success.
     */
    public static function aptInstall(string $package):bool{
        if(cmd::which('apt-get') === null){
            mklog(3, "apt is not available, please install $package with your package manager");
            return false;
        }
        $command = 'DEBIAN_FRONTEND=noninteractive apt-get install -y -qq ' . escapeshellarg($package);
        if(self::sudo($command) === 0){
            return true;
        }
        // Package lists can be stale or missing (fresh installs, containers), refresh and retry once.
        return self::updateApt(true) && self::sudo($command) === 0;
    }
    /**
     * Runs apt update under sudo, has a 1 hour timeout.
     *
     * @param boolean $ignoreTimeout Weather to ignore the timeout.
     * @return boolean Weather the update was a success or an update was done in the last hour and ignoretimeout is false.
     */
    public static function updateApt(bool $ignoreTimeout=false):bool{
        if(!$ignoreTimeout && (time() - self::$lastAptUpdate) < 3600){
            return true;
        }

        mklog(1, "Running apt update");

        if(self::sudo("apt-get update -qq") === 0){
            self::$lastAptUpdate = time();
            return true;
        }
        return false;
    }
}
/**
 * Read and write persistant named values.
 */
class settings{
    private static string $settingsFile = "settings.json";
    public static function init():void{
        //Check if settings file does not exist
        if(!is_file(self::$settingsFile)){
            mklog(0,'Settings file does not exist, creating file');
            
            if(!files::mkFile(self::$settingsFile, "[]")){
                mklog(2,'Failed to create settings file');
            }
        }
    }
    public static function command(string $line):void{
        $lines = explode(" ",$line);
        if($lines[0] === "backup"){
            self::backup();
        }
    }
    /**
     * Create a timestamped backup of the current settings file.
     * @return bool Weather the backup was successful.
     */
    public static function backup():bool{
        if(!files::copyFile(self::$settingsFile, "backups/settings-" . time() . ".json", false)){
            mklog(3,'Failed to create a backup of the settings file');
            return false;
        }

        mklog(1,'Created backup of the settings file');
        return true;
    }
    /**
     * Check if a setting is set.
     * @param string $settingName The name of the setting.
     * @return bool Weather the setting is set.
     */
    public static function isset(string $settingName):bool{
        $settings = json::readFile(self::$settingsFile, false);
        if(!is_array($settings)){
            return false;
        }

        $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2);
        if(isset($trace[1]['class'])){
            $settingName = $trace[1]['class'] . "/" . $settingName;
        }

        return (bool) self::doAction($settings, $settingName, "isset");
    }
    /**
     * Read a setting.
     * @param string $settingName The name of the setting.
     * @return mixed The value of the setting or null on failure.
     */
    public static function read(string $settingName):mixed{
        $settings = json::readFile(self::$settingsFile, false);
        if(!is_array($settings)){
            return null;
        }

        $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2);
        if(isset($trace[1]['class'])){
            $settingName = $trace[1]['class'] . "/" . $settingName;
        }

        return self::doAction($settings, $settingName, "read");
    }
    /**
     * Sets a setting to a specific value.
     * @param string $settingName The name of the setting.
     * @param mixed $settingValue The value to set the setting to.
     * @param bool $overwrite Weather to overwrite an existing setting.
     * @return bool Weather the setting was set.
     */
    public static function set(string $settingName, mixed $settingValue, bool $overwrite=false):bool{
        $settings = json::readFile(self::$settingsFile, false);
        if(!is_array($settings)){
            return false;
        }

        $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2);
        if(isset($trace[1]['class'])){
            $settingName = $trace[1]['class'] . "/" . $settingName;
        }

        if(!self::doAction($settings, $settingName, "write", $settingValue, $overwrite)){
            return false;
        }

        if(!json::writeFile(self::$settingsFile, $settings, true)){
            return false;
        }

        return true;
    }
    /**
     * Unsets a setting.
     * @param string $settingName The setting name.
     * @return bool Weather the setting was unset.
     */
    public static function unset(string $settingName):bool{
        $settings = json::readFile(self::$settingsFile, false);
        if(!is_array($settings)){
            return false;
        }

        $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2);
        if(isset($trace[1]['class'])){
            $settingName = $trace[1]['class'] . "/" . $settingName;
        }

        if(!self::doAction($settings, $settingName, "unset")){
            return false;
        }

        if(!json::writeFile(self::$settingsFile, $settings, true)){
            return false;
        }

        return true;
    }
    /**
     * Performs isset/read/write/unset on a nested array using a "/"-delimited path,
     * e.g. "name1/name2" targets $array['name1']['name2'].
     * 
     * @param array &$array The array to do the action on.
     * @param string $name The name of the setting.
     * @param string $action The action to do, isset/read/write/unset.
     * @param mixed|null $value The value to store at the named variable.
     * @param bool $overwrite Weather to overwrite an existing value.
     * @return mixed For isset/write/unset true on success or false on failure, read returns the stored value on success or null on failure, returns null if an invalid action is specified.
     */
    public static function doAction(array &$array, string $name, string $action="isset", mixed $value=null, bool $overwrite=false):mixed{
        if(!in_array($action, ["isset","read","write","unset"])){
            return null;
        }

        // Split the path into individual keys, e.g. "a/b/c" -> ["a", "b", "c"]
        $keys = explode("/", $name);

        // $ref will "follow" us down into the array as we descend through each key.
        // Using a reference (&) means changes made through $ref actually modify
        // the original $array, not a copy of it.
        $ref = &$array;

        foreach($keys as $i => $key){
            // True when we're on the last key in the path — i.e. the key we're
            // actually trying to isset/read/write/unset, as opposed to an
            // intermediate key we just need to step through.
            $isLast = ($i === array_key_last($keys));

            if($isLast){
                // array_key_exists() (not isset()) is used deliberately here so that
                // a key explicitly set to null still counts as "set". isset() would
                // return false for a null value, which would make a stored null
                // indistinguishable from a setting that was never set at all.
                $isset = is_array($ref) && array_key_exists($key, $ref);

                if($action === "isset") return $isset;

                if($action === "read") return $isset ? $ref[$key] : null;

                if($action === "write"){
                    // Refuse to clobber an existing value unless $overwrite is true
                    if($isset && !$overwrite) return false;
                    $ref[$key] = $value;
                    return true;
                }

                if($action === "unset"){
                    // Nothing to remove if it was never set
                    if(!$isset) return false;
                    unset($ref[$key]);
                    return true;
                }
            }

            // --- We're not on the last key yet, so we need to step deeper ---

            // If a previous step turned $ref into something that isn't an array
            // (e.g. a setting was previously stored as a string, and now we're
            // trying to treat it like a nested container), we can't descend
            // any further — bail out with an error instead of crashing.
            if(!is_array($ref)){
                mklog(2, "Unable to read/set setting in non-array");
                return null;
            }

            // If this intermediate key doesn't exist yet:
            if(!array_key_exists($key, $ref)){
                // For isset/read/unset, there's nothing here to find — stop early.
                if($action === "isset") return false;
                if($action === "read") return null;
                if($action === "unset") return false;

                // For "write", auto-vivify: create an empty array at this key so
                // we have somewhere to continue descending into. E.g. writing to
                // "a/b/c" when $array['a'] doesn't exist yet will create
                // $array['a'] = [] here, then keep going to create ['b'] next, etc.
                $ref[$key] = [];
            }

            // Move $ref one level deeper into the array, following this key.
            // The "&" keeps it a reference to the real nested array, not a copy.
            $ref = &$ref[$key];
        }

        return null;
    }
}
/**
 * System and environment information.
 */
class sysenv{
    /**
     * Returns the full detected environment info.
     * Cached per-request (static var) since none of this changes mid-script.
     */
    public static function info():array{
        static $cache = null;
        if(is_array($cache)){
            return $cache;
        }

        $family = self::detectFamily();

        $data = [
            'family'      => $family,        // windows | linux | darwin | bsd | unknown
            'distro'      => null,           // ubuntu, debian, linuxmint, kali, ... (linux only)
            'distro_like' => [],             // e.g. ['debian'] for mint/kali - fallback matching
            'version'     => null,           // full version: 22.04, 12, 11, 10, 23.1 ...
            'major'       => null,           // major version only: 22, 12, 11, 10, 23 ...
            'build'       => null,           // windows build number, if applicable
            'arch'        => self::detectArch(),
            'id'          => null,           // combined normalized id, e.g. "ubuntu-22"
        ];

        switch ($family) {
            case 'windows':
                $win = self::detectWindows();
                $data['version'] = $win['version'];
                $data['major']   = $win['version']; // already just "10" / "11"
                $data['build']   = $win['build'];
                $data['id']      = 'windows-' . $win['version'];
                break;

            case 'linux':
                $lin = self::detectLinuxDistro();
                $data['distro']      = $lin['id'];
                $data['distro_like'] = $lin['id_like'];
                $data['version']     = $lin['version'];
                $data['major']       = $lin['major'];
                $data['id']          = $lin['id'] . ($lin['major'] ? '-' . $lin['major'] : '');
                break;

            case 'darwin':
                $ver = trim((string) shell_exec('sw_vers -productVersion 2>/dev/null'));
                $ver = $ver !== '' ? $ver : php_uname('r');
                $data['version'] = $ver;
                $data['major']   = self::majorVersion($ver);
                $data['id']      = 'darwin-' . $data['major'];
                break;

            default:
                $data['id'] = 'unknown';
        }

        return $cache = $data;
    }
    /**
     * Gets info on the terminal session php-cli is running in.
     * Platform info (windows/linux/etc.) lives in sysenv::info().
     * Cached per-request (static var) since none of this changes mid-script.
     *
     * @return array An array of booleans with string keys; desktop, headless, remote_desktop, ssh,
     *               modern_terminal, compat_layer, wsl, tty, interactive, daemon_or_cron.
     */
    public static function terminalInfo():array{
        static $cache = null;
        if(is_array($cache)){
            return $cache;
        }

        $family = self::info()['family'];

        // Unified environment accessor
        $env = static fn(string $key): string|false => getenv($key);

        // --- Detect TTY / interactive console ---
        // STDIN/STDOUT are only defined under the CLI SAPI
        $hasTty = false;
        if(defined('STDIN') && defined('STDOUT')){
            if(function_exists('stream_isatty')){
                $hasTty = @stream_isatty(STDIN) || @stream_isatty(STDOUT);
            }
            elseif(function_exists('posix_isatty')){
                $hasTty = @posix_isatty(STDIN) || @posix_isatty(STDOUT);
            }
        }

        // --- Shared checks ---
        $isSSH = !empty($env('SSH_CLIENT')) || !empty($env('SSH_TTY'));

        // --- Defaults ---
        $isDesktop        = false;
        $isRemoteDesktop  = false;
        $isModernTerminal = false;
        $isCompatLayer    = false;
        $isWSL            = false;

        switch ($family) {
            case 'windows':
                // CLIENTNAME is far more reliable than SESSIONNAME
                // Local sessions normally report "Console"
                // RDP sessions report remote client hostname
                $clientName = $env('CLIENTNAME');
                $isRemoteDesktop = !empty($clientName) && strtoupper($clientName) !== 'CONSOLE';

                // If we have a TTY and are not running through SSH,
                // assume an interactive desktop session
                $isDesktop = $hasTty && !$isSSH;

                // Modern terminal detection
                $isModernTerminal =
                    !empty($env('WT_SESSION')) ||      // Windows Terminal
                    !empty($env('WT_PROFILE_ID')) ||
                    !empty($env('ConEmuPID')) ||       // ConEmu
                    !empty($env('TERM_PROGRAM')) ||    // VSCode/etc
                    !empty($env('ANSICON'));

                // Compatibility / subsystem layers
                $isCompatLayer =
                    !empty($env('MSYSTEM')) ||         // MSYS2 / Git Bash
                    !empty($env('CYGWIN'));
                break;

            case 'linux':
                // WSL: WSL_DISTRO_NAME / WSL_INTEROP are set for processes launched through wsl.exe.
                // The interop file can be "WSLInterop" or "WSLInterop-late" depending on WSL version.
                // Under WSL there is no Linux desktop - Windows owns it - so 'desktop' stays false
                // and callers should check 'wsl' to open windows via Windows interop instead.
                $isWSL =
                    !empty($env('WSL_DISTRO_NAME')) ||
                    !empty($env('WSL_INTEROP')) ||
                    file_exists('/proc/sys/fs/binfmt_misc/WSLInterop') ||
                    file_exists('/proc/sys/fs/binfmt_misc/WSLInterop-late');

                $hasDisplay = !empty($env('DISPLAY')) || !empty($env('WAYLAND_DISPLAY'));

                $hasDesktopSession =
                    !empty($env('DESKTOP_SESSION')) ||
                    !empty($env('XDG_CURRENT_DESKTOP')) ||
                    !empty($env('GNOME_DESKTOP_SESSION_ID')) ||
                    !empty($env('KDE_FULL_SESSION'));

                $isDesktop = $hasDisplay && $hasDesktopSession && !$isSSH;

                // Remote desktop detection
                $isRemoteDesktop = !empty($env('XRDP_SESSION')) || !empty($env('X2GO_SESSION'));

                // Modern terminal detection
                $term        = $env('TERM');
                $termProgram = $env('TERM_PROGRAM');

                $isModernTerminal = !empty($env('VTE_VERSION')) || !empty($termProgram) ||
                    in_array(
                        $term,
                        [
                            'xterm-256color',
                            'screen-256color',
                            'tmux-256color',
                            'alacritty',
                            'wezterm',
                        ],
                        true
                    );

                // Wine / WSL / compatibility layers
                $isCompatLayer = $isWSL || !empty($env('WINEPREFIX'));
                break;

            default:
                $isDesktop = $hasTty && !$isSSH;
        }

        return $cache = [
            // Environment type
            'desktop'         => $isDesktop,
            'headless'        => !$isDesktop,
            'remote_desktop'  => $isRemoteDesktop,
            'ssh'             => $isSSH,
            'modern_terminal' => $isModernTerminal,
            'compat_layer'    => $isCompatLayer,
            'wsl'             => $isWSL,

            // TTY / interactivity
            'tty'             => $hasTty,
            'interactive'     => $hasTty && !$isSSH,
            'daemon_or_cron'  => !$hasTty && !$isSSH,
        ];
    }
    /**
     * Check compatibility against a list of allowed patterns.
     * Supports exact ids, distro-only (no version = any version),
     * and "*-like" family fallbacks via distro_like.
     *
     * Examples:
     *   sysenv_matches(['ubuntu-22', 'ubuntu-24'])
     *   sysenv_matches(['ubuntu'])              // any ubuntu version
     *   sysenv_matches(['debian'])              // matches debian AND mint/kali (via id_like)
     *   sysenv_matches(['windows-10', 'windows-11'])
     */
    public static function matches(array $allowed):bool{
        $info = self::info();

        foreach ($allowed as $pattern) {
            // Exact full id match
            if ($pattern === $info['id']) {
                return true;
            }
            // Distro/family-only match (no version specified)
            if ($info['distro'] !== null && $pattern === $info['distro']) {
                return true;
            }
            if ($info['family'] !== null && $pattern === $info['family']) {
                return true;
            }
            // "id_like" fallback, e.g. pattern "debian" matches Mint/Kali
            if (in_array($pattern, $info['distro_like'], true)) {
                return true;
            }
        }

        return false;
    }
    public static function architecture():string{
        return self::info()['arch'];
    }
    /** Is this a 64-bit architecture? */
    public static function is64bit():bool{
        return in_array(self::info()['arch'], ['x86_64', 'amd64', 'arm64', 'aarch64'], true);
    }
    private static function detectFamily():string{
        return match (PHP_OS_FAMILY){
            'Windows' => 'windows',
            'Linux'   => 'linux',
            'Darwin'  => 'darwin',
            'BSD'     => 'bsd',
            default   => 'unknown',
        };
    }
    private static function detectArch():string{
        $m = strtolower(php_uname('m'));
        return match($m){
            'x86_64', 'amd64', 'x64'              => 'amd64',
            'aarch64', 'arm64'                    => 'arm64',
            'i386', 'i486', 'i586', 'i686', 'x86' => 'x86',
            ''                                    => 'unknown',
            default                               => $m,
        };
    }
    /** Extracts the major (leading numeric) component from a version string. */
    private static function majorVersion(?string $version):?string{
        if($version === null || $version === ''){
            return null;
        }
        if(preg_match('/^(\d+)/', $version, $m)){
            return $m[1];
        }
        return $version;
    }
    /**
     * Reads /etc/os-release for machine-readable distro identity.
     * ID = e.g. ubuntu, debian, linuxmint, kali, fedora, arch
     * ID_LIKE = space separated fallback family, e.g. "debian" for mint/kali
     */
    private static function detectLinuxDistro():array{
        $result = ['id' => 'linux', 'id_like' => [], 'version' => null, 'major' => null];

        if (is_readable('/etc/os-release')) {
            $data = parse_ini_file('/etc/os-release') ?: [];

            if (!empty($data['ID'])) {
                $result['id'] = strtolower($data['ID']);
            }
            if (!empty($data['ID_LIKE'])) {
                $result['id_like'] = array_map('strtolower', explode(' ', $data['ID_LIKE']));
            }
            if (!empty($data['VERSION_ID'])) {
                $result['version'] = $data['VERSION_ID'];
                $result['major']   = self::majorVersion($data['VERSION_ID']);
            }
        }

        return $result;
    }
    /**
     * Windows 10 vs 11 both report kernel "10.0.x" - the only reliable
     * signal is the build number. 22000+ = Windows 11.
     */
    private static function detectWindows():array{
        $build = null;

        $out = shell_exec('reg query "HKLM\SOFTWARE\Microsoft\Windows NT\CurrentVersion" /v CurrentBuildNumber 2>NUL');
        if ($out && preg_match('/CurrentBuildNumber\s+REG_SZ\s+(\d+)/i', $out, $m)) {
            $build = (int) $m[1];
        }

        // Fallback if registry query fails for some reason
        if ($build === null) {
            $release = php_uname('r'); // e.g. "10.0.22631"
            if (preg_match('/(\d+)$/', $release, $m)) {
                $build = (int) $m[1];
            }
        }

        $version = ($build !== null && $build >= 22000) ? '11' : '10';

        return ['version' => $version, 'build' => $build];
    }

    // Processes
    private static $cpuSamples = [];
    private static $cpuCount = null;
    private static $clockTicks = null;
    private static $kernel32 = null;

    /**
     * Gets the name of a running process.
     *
     * @param integer $pid The process id.
     * @return string|null The name, e.g. "java.exe" on Windows or "java" on Linux, or null if there is no such process.
     */
    public static function processName(int $pid):?string{
        if($pid < 1){
            return null;
        }

        if(PHP_OS_FAMILY === 'Windows'){
            return self::tasklistRow($pid)[0] ?? null;
        }

        $name = @file_get_contents("/proc/$pid/comm");
        return is_string($name) ? trim($name) : null;
    }
    /**
     * Gets the memory a process is using (its working set on Windows, resident memory on Linux).
     *
     * @param integer $pid The process id.
     * @return integer|null The memory in megabytes, or null if there is no such process.
     */
    public static function processMemory(int $pid):?int{
        if($pid < 1){
            return null;
        }

        if(PHP_OS_FAMILY === 'Windows'){
            $row = self::tasklistRow($pid);
            if(!isset($row[4])){
                return null;
            }
            // e.g. "1,234,567 K", the thousands separator depends on the language Windows is set to.
            $kb = preg_replace('/\D/', '', $row[4]);
            return $kb === '' ? null : intdiv((int) $kb, 1024);
        }

        $status = @file_get_contents("/proc/$pid/status");
        if(!is_string($status) || !preg_match('/^VmRSS:\s+(\d+)\s+kB/m', $status, $m)){
            return null;
        }
        return intdiv((int) $m[1], 1024);
    }
    /**
     * Gets how much of the whole computer's CPU a process is using, like Task Manager.
     * It is measured between calls for the same process, the first call measures over a short moment.
     * It is measured at most every half a second, calls in between return the last value.
     * On Windows this needs the ffi extension to be fast, without it PowerShell is used instead, which takes a moment, so it is measured at most every 3 seconds.
     *
     * @param integer $pid The process id.
     * @return float|null The percentage from 0 to 100, or null if there is no such process.
     */
    public static function processCpuUsage(int $pid):?float{
        if($pid < 1){
            return null;
        }

        $minInterval = (PHP_OS_FAMILY === 'Windows' && self::kernel32() === null) ? 3.0 : 0.5;
        $previous = self::$cpuSamples[$pid] ?? null;
        if($previous !== null && microtime(true) - $previous['time'] < $minInterval){
            return $previous['usage'];
        }

        if($previous === null){
            $seconds = self::processCpuSeconds($pid);
            if($seconds === null){
                return null;
            }
            $previous = ['time' => microtime(true), 'cpu' => $seconds, 'usage' => 0.0];
            usleep(250000);
        }

        $seconds = self::processCpuSeconds($pid);
        $now = microtime(true);
        if($seconds === null){
            unset(self::$cpuSamples[$pid]);
            return null;
        }

        $elapsed = ($now - $previous['time']) * self::cpuCount();
        $usage = $elapsed > 0 ? ($seconds - $previous['cpu']) / $elapsed * 100 : 0.0;
        $usage = round(min(max($usage, 0.0), 100.0), 1);

        self::$cpuSamples[$pid] = ['time' => $now, 'cpu' => $seconds, 'usage' => $usage];
        return $usage;
    }
    /**
     * Lists the processes a process started.
     *
     * @param integer $pid The parent process id.
     * @return array Process id => name, e.g. [1234 => "java.exe"], empty if there are none.
     */
    public static function childProcesses(int $pid):array{
        if($pid < 1){
            return [];
        }

        $children = [];

        if(PHP_OS_FAMILY === 'Windows'){
            $lines = self::powershell('Get-CimInstance Win32_Process -Filter "ParentProcessId=' . $pid . '" | ForEach-Object { "$($_.ProcessId)|$($_.Name)" }');
            foreach($lines ?? [] as $line){
                $parts = explode('|', trim($line), 2);
                if(count($parts) === 2 && ctype_digit($parts[0])){
                    $children[(int) $parts[0]] = $parts[1];
                }
            }
            return $children;
        }

        foreach(glob('/proc/[0-9]*/stat') ?: [] as $statFile){
            $stat = @file_get_contents($statFile);
            if(!is_string($stat)){
                continue; // it exited while looking
            }
            // "1234 (name) S 1000 ...", the name can contain spaces and brackets so split at the last ")".
            $open = strpos($stat, '(');
            $close = strrpos($stat, ')');
            if($open === false || $close === false){
                continue;
            }
            $fields = explode(' ', substr($stat, $close + 2));
            if((int) ($fields[1] ?? 0) === $pid){
                $children[(int) substr($stat, 0, $open - 1)] = substr($stat, $open + 1, $close - $open - 1);
            }
        }
        ksort($children);
        return $children;
    }
    /**
     * Stops a process straight away, without letting it save anything.
     *
     * @param integer $pid The process id.
     * @param boolean $tree Also stop the processes it started, and theirs.
     * @return boolean Whether the process was stopped.
     */
    public static function killProcess(int $pid, bool $tree=false):bool{
        if($pid < 1 || $pid === getmypid()){
            return false;
        }

        if(PHP_OS_FAMILY === 'Windows'){
            exec('taskkill /F ' . ($tree ? '/T ' : '') . '/PID ' . $pid . ' 2>NUL', $out, $code);
            return $code === 0;
        }

        if($tree){
            foreach(self::childProcesses($pid) as $childPid => $name){
                self::killProcess($childPid, true);
            }
        }

        if(function_exists('posix_kill')){
            return posix_kill($pid, 9);
        }
        exec('kill -9 ' . $pid . ' 2>/dev/null', $out, $code);
        return $code === 0;
    }
    /**
     * Gets the number of logical processors.
     *
     * @return integer The number of logical processors, at least 1.
     */
    public static function cpuCount():int{
        if(self::$cpuCount !== null){
            return self::$cpuCount;
        }

        $count = 0;
        if(PHP_OS_FAMILY === 'Windows'){
            $count = (int) getenv('NUMBER_OF_PROCESSORS');
        }
        else{
            $cpuinfo = @file_get_contents('/proc/cpuinfo');
            if(is_string($cpuinfo)){
                $count = preg_match_all('/^processor\s*:/m', $cpuinfo);
            }
        }

        return self::$cpuCount = max(1, $count);
    }
    /**
     * Total CPU time a process has used, in seconds.
     */
    private static function processCpuSeconds(int $pid):?float{
        if(PHP_OS_FAMILY === 'Windows'){
            $kernel32 = self::kernel32();
            if($kernel32 !== null){
                return self::windowsProcessCpuSeconds($kernel32, $pid);
            }

            $lines = self::powershell('(Get-Process -Id ' . $pid . ' -ErrorAction Stop).TotalProcessorTime.TotalSeconds.ToString([cultureinfo]::InvariantCulture)');
            $value = trim($lines[0] ?? '');
            return is_numeric($value) ? (float) $value : null;
        }

        $stat = @file_get_contents("/proc/$pid/stat");
        $close = is_string($stat) ? strrpos($stat, ')') : false;
        if($close === false){
            return null;
        }
        // Fields after the name start at field 3 (state), utime and stime are fields 14 and 15, in clock ticks.
        $fields = explode(' ', substr($stat, $close + 2));
        if(!isset($fields[12])){
            return null;
        }

        if(self::$clockTicks === null){
            $ticks = (int) trim((string) @shell_exec('getconf CLK_TCK 2>/dev/null'));
            self::$clockTicks = $ticks > 0 ? $ticks : 100;
        }

        return ((int) $fields[11] + (int) $fields[12]) / self::$clockTicks;
    }
    /**
     * Total CPU time a process has used on Windows, asked from Windows directly, which takes microseconds rather than starting PowerShell.
     */
    private static function windowsProcessCpuSeconds(FFI $kernel32, int $pid):?float{
        // PROCESS_QUERY_LIMITED_INFORMATION is enough for both calls, and is allowed for more processes than full query access.
        $handle = $kernel32->OpenProcess(0x1000, 0, $pid);
        if($handle === null || FFI::isNull($handle)){
            return null;
        }

        try{
            // A process that has ended can still be opened while something holds a handle to it, as proc_open does for processes it started.
            $exitCode = $kernel32->new('uint32_t');
            if(!$kernel32->GetExitCodeProcess($handle, FFI::addr($exitCode)) || $exitCode->cdata !== 259){ // 259 is STILL_ACTIVE
                return null;
            }

            $creation = $kernel32->new('FILETIME');
            $exit = $kernel32->new('FILETIME');
            $kernel = $kernel32->new('FILETIME');
            $user = $kernel32->new('FILETIME');
            if(!$kernel32->GetProcessTimes($handle, FFI::addr($creation), FFI::addr($exit), FFI::addr($kernel), FFI::addr($user))){
                return null;
            }

            // FILETIMEs are counts of 100 nanoseconds, split into two 32 bit halves.
            $ticks = ($kernel->high + $user->high) * 4294967296 + $kernel->low + $user->low;
            return $ticks / 10000000;
        }
        finally{
            $kernel32->CloseHandle($handle);
        }
    }
    /**
     * The Windows functions used to measure processes, or null when they can't be used, for example on Linux or without the ffi extension.
     */
    private static function kernel32():?FFI{
        if(self::$kernel32 === null){
            self::$kernel32 = false;

            // 32 bit PHP is left to PowerShell, as kernel32 uses a different calling convention there.
            if(PHP_OS_FAMILY === 'Windows' && PHP_INT_SIZE === 8 && extension_loaded('ffi')){
                try{
                    self::$kernel32 = FFI::cdef('
                        typedef struct { uint32_t low; uint32_t high; } FILETIME;
                        void* OpenProcess(uint32_t desiredAccess, int inheritHandle, uint32_t processId);
                        int GetExitCodeProcess(void* process, uint32_t* exitCode);
                        int GetProcessTimes(void* process, FILETIME* creationTime, FILETIME* exitTime, FILETIME* kernelTime, FILETIME* userTime);
                        int CloseHandle(void* handle);
                    ', 'kernel32.dll');
                }
                catch(Throwable $e){
                    mklog(2, "Could not use the ffi extension to measure processes, PowerShell will be used instead which is slower: " . $e->getMessage());
                }
            }
        }

        return self::$kernel32 ?: null;
    }
    /**
     * A process's row from tasklist: name, pid, session name, session number, memory.
     */
    private static function tasklistRow(int $pid):?array{
        exec('tasklist /FI "PID eq ' . $pid . '" /FO CSV /NH 2>NUL', $out, $code);
        foreach($out as $line){
            $row = str_getcsv($line, ',', '"', '');
            if(count($row) >= 5 && (int) $row[1] === $pid){
                return $row;
            }
        }
        return null;
    }
    /**
     * Runs a PowerShell script, passed encoded so nothing in it needs quoting.
     *
     * @return array|null The lines it printed, or null if it failed.
     */
    private static function powershell(string $script):?array{
        [$code, $output] = windowscmd::powershell($script);
        return $code === 0 ? $output : null;
    }
}
/**
 * Run a method from the command line
 */
class timetest{
    public static function command(string $line):void{
        $startTime = microtime(true);

        $line = str_replace("\\","\\\\",$line);

        $return = eval("return $line;");

        echo "\nReturn: " . json_encode($return,JSON_PRETTY_PRINT) . "\n";

        $endTime = microtime(true);
        echo "\nTime Taken: " . round($endTime - $startTime,6) . " seconds.\n";
    }
}
/**
 * Read and write text files.
 */
class txtrw{
    /**
     * Creates a text file.
     *
     * @param string $file The path to the file.
     * @param string $content The content to put into the file.
     * @param boolean $overwrite Weather to overwrite any existing file.
     * @return boolean Indicates success.
     */
    public static function mktxt(string $file, string $content, bool $overwrite=false):bool{
        return files::mkFile($file, $content, "w", $overwrite);
    }
    /**
     * Reads a text file.
     *
     * @param string $file The path to the file.
     * @param boolean $createIfNonexistant Weather to create the file if it does not exist.
     * @return string|false The contents of the file on success or false on failure.
     */
    public static function readtxt(string $file, bool $createIfNonexistant=false):string|false{
        if(!is_file($file)){
            if($createIfNonexistant){
                mklog(0, 'Creating nonexistant file for reading with no contents');
                if(self::mktxt($file, "")){
                    return "";
                }
                else{
                    mklog(2, 'Failed to create file to read ' . $file);
                    return false;
                }
            }
            else{
                mklog(2, 'Failed to read from nonexistant file ' . $file);
                return false;
            }
        }
        else{
            $filecontents = file_get_contents($file);
            if(is_string($filecontents)){
                return $filecontents;
            }
            else{
                mklog(2, "Failed to read from file: " . $file);
                return false;
            }
        }
    }
    /**
     * Replace a specific line in a text file.
     *
     * @param string|array $input Either a list of lines or a path to a file.
     * @param string $starting What the line to be replaced starts with.
     * @param string $replacement The entire line replacement.
     * @param array $comments A list of symbols where lines beginning with any of these will be skipped when looking for which line to replace.
     * @return boolean|array If the input was a file path then a booleain indicating success will be returned, if the input was a list of lines, a list of lines will be returned.
     */
    public static function replaceLineBeginingWith(string|array $input, string $starting, string $replacement, array $comments=['#','//']):bool|array{
        if(is_string($input)){
            if(!is_file($input)){
                mklog(2, 'File ' . $input . ' does not exist');
                return false;
            }

            $lines = file($input);
            if(!is_array($lines)){
                mklog(2, 'Failed to read from file ' . $input);
                return false;
            }
        }
        else{
            if(!array_is_list($input)){
                mklog(2, 'Cannot use non list array for input');
                return false;
            }
            $lines = $input;
        }

        if(!array_is_list($comments)){
            mklog(2, 'Cannot use non list array for comments');
            return false;
        }

        $commentsLength = [];
        foreach($comments as $comment){
            $commentsLength[$comment] = strlen($comment);
        }
        unset($comments);
        
        $count = strlen($starting);
        $somethingHappened = false;
        foreach($lines as $index => $line){
            $line = trim($line);
            if(empty($line)){
                continue;
            }

            foreach($commentsLength as $comment => $commentLength){
                if(substr($line, 0, $commentLength) === $comment){
                    continue 2;
                }
            }

            if(substr($line,0,$count) === $starting){
                $lines[$index] = $replacement . "\n";
                $somethingHappened = true;
                break;
            }
        }

        if(!$somethingHappened){
            return false;
        }

        if(is_string($input)){
            return self::mktxt($input, implode($lines), true);
        }

        return $lines;
    }
}
/**
 * Reading command line input.
 */
class user_input{
    private static bool $inputEnded = false;
    public static function inputEnded():bool{
        return self::$inputEnded;
    }
    /**
     * Waits for the user to input something in the command line.
     *
     * @param boolean $newline Weather to output a newline for the user to type on.
     * @param boolean $returnArray Weather to parse the inputted line using cli::parseLine().
     * @return string|array The inputted string or the parseLine output.
     */
    public static function await($newline=false, $returnArray=false):string|array{
        if($newline){
            echo "\n";
        }

        $return = readline(">");
        if($return === false){
            self::$inputEnded = true;
            $return = "";
        }
        readline_add_history($return);

        if($returnArray){
            $return = cli::parseLine($return);
        }
        return $return;
    }
    /**
     * Asks the user to input yes (y) or no (n).
     * @param boolean $newline Weather to print a newline before the y/n prompt.
     * @return boolean Weather the input was yes.
     */
    public static function yesNo(bool $newline=true):bool{
        while(true){
            if($newline){
                echo "\n";
            }
            echo "y/n ";
            $line = readline(">");
            // No input left (no terminal, or piped answers ran out): nobody can answer, so treat it as no.
            if($line === false){
                echo "\n";
                return false;
            }
            readline_add_history($line);

            $res = substr(trim(strtolower($line)), 0, 1);
            if($res === "y"){
                return true;
            }
            if($res === "n"){
                return false;
            }
        }
    }
}
/**
 * Functions for windows specific things.
 */
class windowscmd{
    /**
     * Quote one argument using Windows command-line rules, escape quotes and slashes.
     * @param string $a The argument that will be quoted.
     * @return string The quoted argument.
     */
    public static function processArg(string $a): string {
        if($a !== '' && !preg_match('/[\s"]/', $a)){
            return $a;
        }
        $a = preg_replace('/(\\\\*)"/', '$1$1\\"', $a); // escape quotes (and backslashes before them)
        $a = preg_replace('/(\\\\+)$/', '$1$1', $a);    // double trailing backslashes
        return '"' . $a . '"';
    }
    /**
     * Start $exe elevated (triggers UAC) and waits for the exe to exit.
     * @param string $exe 
     * @param array $args 
     * @return int The exit code of the process or 1223 (ERROR_CANCELLED) if the user clicks "No" on the UAC prompt.
     */
    public static function runElevated(string $exe, array $args = []): int {
        $argStr  = implode(' ', array_map('windowscmd::processArg', $args));

        $script = 'try { $p = Start-Process -FilePath ' . self::psQuote($exe)
            . ($argStr !== '' ? ' -ArgumentList ' . self::psQuote($argStr) : '')
            . ' -Verb RunAs -Wait -PassThru; exit $p.ExitCode } catch { exit 1223 }';

        // -EncodedCommand (UTF-16LE base64) avoids cmd.exe/PowerShell quoting problems entirely
        $encoded = base64_encode(iconv('UTF-8', 'UTF-16LE', $script));
        passthru("powershell -NoProfile -ExecutionPolicy Bypass -EncodedCommand $encoded", $code);
        return $code;
    }
    /**
     * Quotes a string.
     * @param string $s The string to be quoted.
     * @return string The quoted string.
     */
    public static function psQuote(string $s):string{
        return "'" . str_replace("'", "''", $s) . "'";
    }
    /**
     * Adds a folder to the current user's PATH (HKCU\Environment\Path) and to this process's PATH.
     * Keeps the registry value as REG_EXPAND_SZ so entries like %USERPROFILE%\... keep working, skips folders already in it
     * (compared after expanding variables, ignoring case and trailing slashes), and tells Windows so newly started programs see it.
     * Terminals that are already open need restarting.
     *
     * @param string $dir The folder to add.
     * @param bool $prepend Put it at the front of PATH instead of the end.
     * @return bool Whether the folder is in the user PATH now (added or already there).
     */
    public static function addToUserPath(string $dir, bool $prepend=false):bool{
        $dir = rtrim(trim($dir), '\\/');
        // A ; would split it into two PATH entries, and " can't appear in a Windows path.
        if($dir === '' || strpbrk($dir, ';"') !== false){
            mklog(2, "Not adding '$dir' to user PATH: it is empty or contains ; or \"");
            return false;
        }

        // Sent as -EncodedCommand so quotes in the path (e.g. a username with an apostrophe) can't break it.
        $ps = '$dir = ' . self::psQuote($dir) . "\n" . '$prepend = ' . ($prepend ? '$true' : '$false') . "\n" . <<<'PS'
$ErrorActionPreference = 'Stop'
$norm = { param($p) [Environment]::ExpandEnvironmentVariables($p).Trim().TrimEnd('\', '/').ToLowerInvariant() }
# The registry is read and written directly: [Environment]::SetEnvironmentVariable would expand %VARIABLES% and save PATH as REG_SZ.
$key = [Microsoft.Win32.Registry]::CurrentUser.CreateSubKey('Environment')
$exists = $false
try {
    $current = [string]$key.GetValue('Path', '', [Microsoft.Win32.RegistryValueOptions]::DoNotExpandEnvironmentNames)
    $parts = @($current -split ';' | Where-Object { $_.Trim() -ne '' })
    $target = & $norm $dir
    foreach ($p in $parts) { if ((& $norm $p) -eq $target) { $exists = $true; break } }
    if (-not $exists) {
        if ($prepend) { $parts = @($dir) + $parts } else { $parts = $parts + @($dir) }
        $key.SetValue('Path', ($parts -join ';'), [Microsoft.Win32.RegistryValueKind]::ExpandString)
    }
} finally { $key.Close() }
if ($exists) { 'EXISTS' } else {
    # Writing the registry directly doesn't tell Windows. Setting and removing a throwaway variable this way does,
    # so programs started afterwards (e.g. from Explorer) get the new PATH.
    $tmp = 'PHP_CLI_PATH_REFRESH_' + [guid]::NewGuid().ToString('N')
    [Environment]::SetEnvironmentVariable($tmp, '1', 'User')
    [Environment]::SetEnvironmentVariable($tmp, $null, 'User')
    'ADDED'
}
PS;
        exec('powershell -NoProfile -NonInteractive -EncodedCommand ' . base64_encode(iconv('UTF-8', 'UTF-16LE', $ps)), $out, $code);
        $out = array_map('trim', $out);
        if($code !== 0 || (!in_array('EXISTS', $out, true) && !in_array('ADDED', $out, true))){
            mklog(3, "Failed to add $dir to user PATH (powershell exit $code)");
            return false;
        }

        // This process too, so anything PHP-CLI starts from now on sees it.
        $current = rtrim((string) getenv('PATH'), ';');
        $entries = array_map(fn($p) => strtolower(rtrim(trim($p), '\\/')), explode(';', $current));
        if(!in_array(strtolower($dir), $entries, true)){
            if(!putenv('PATH=' . ($prepend ? $dir . ';' . $current : $current . ';' . $dir))){
                mklog(2, "Added $dir to user PATH but could not update this process, please restart PHP-CLI to see changes");
            }
        }

        mklog(in_array('EXISTS', $out, true) ? 0 : 1, (in_array('EXISTS', $out, true) ? "$dir is already in" : "Added $dir to") . " user PATH");
        return true;
    }

    /**
     * Runs a PowerShell script and waits for it to finish.
     * The script is passed encoded, so nothing in it needs quoting or escaping, and output comes back as UTF-8.
     * A long script is run from a temporary file instead, as cmd.exe limits a command line to 8191 characters.
     *
     * @param string $script The PowerShell script, can be several lines.
     * @param boolean $includeErrors Put error messages in the output too, by default they are thrown away.
     * @return array [exit code, lines of output]. The exit code is 0 unless the script fails with an uncaught
     *               terminating error (e.g. -ErrorAction Stop) or calls exit with a code. On anything but Windows it is [-1, []].
     */
    public static function powershell(string $script, bool $includeErrors=false):array{
        if(PHP_OS_FAMILY !== 'Windows'){
            mklog(2, "PowerShell can only be run on Windows");
            return [-1, []];
        }

        // Windows PowerShell otherwise writes output in the console's old code page, mangling anything that isn't ASCII.
        $script = '[Console]::OutputEncoding = [Text.Encoding]::UTF8; $OutputEncoding = [Text.Encoding]::UTF8' . "\r\n" . $script;

        $base = 'powershell -NoProfile -NonInteractive -ExecutionPolicy Bypass ';
        $redirect = $includeErrors ? ' 2>&1' : ' 2>NUL';

        $utf16 = @iconv('UTF-8', 'UTF-16LE', $script);
        if($utf16 === false){
            mklog(2, "The PowerShell script is not valid UTF-8");
            return [-1, []];
        }
        $encoded = base64_encode($utf16);

        $tempFile = null;
        if(strlen($encoded) < 7500){
            $command = $base . '-EncodedCommand ' . $encoded;
        }
        else{
            $tempFile = tempnam(sys_get_temp_dir(), 'phpcli');
            if($tempFile === false){
                mklog(2, "Failed to create a temporary file for a long PowerShell script");
                return [-1, []];
            }
            // tempnam makes the file, PowerShell only runs files ending in .ps1.
            @unlink($tempFile);
            $tempFile .= '.ps1';
            // With a byte order mark, as Windows PowerShell reads a file without one in the old code page.
            if(file_put_contents($tempFile, "\xEF\xBB\xBF" . $script) === false){
                mklog(2, "Failed to write a temporary file for a long PowerShell script");
                return [-1, []];
            }
            $command = $base . '-File ' . cmd::arg($tempFile);
        }

        exec($command . $redirect, $output, $code);

        if($tempFile !== null){
            @unlink($tempFile);
        }

        return [$code, $output];
    }
    /**
     * Gets the version of the Microsoft Visual C++ Redistributable that is installed, which PHP and many programs need on Windows.
     * Every Visual C++ from 2015 onwards is version 14 and installs as "14.0", a newer one replacing an older one.
     *
     * @param string $major The registry version, "14.0" for Visual C++ 2015 and newer.
     * @param string|null $arch The architecture: "amd64" (also "x64"), "arm64" or "x86", null for this computer's architecture.
     * @return string|null The version, e.g. "14.44.35211.00", or null if it is not installed or this is not Windows.
     */
    public static function vcRuntimeVersion(string $major="14.0", ?string $arch=null):?string{
        if(PHP_OS_FAMILY !== 'Windows' || preg_match('/^\d+\.\d+$/', $major) !== 1){
            return null;
        }

        $arch = strtolower($arch ?? sysenv::architecture());
        $registryArch = match($arch){
            'amd64', 'x64' => 'x64',
            'arm64' => 'arm64',
            'x86' => 'x86',
            default => null
        };
        if($registryArch === null){
            return null;
        }

        // The installer is 32-bit, so its keys are in the 32-bit view of the registry whatever architecture it installs.
        $key = 'HKLM\\SOFTWARE\\Microsoft\\VisualStudio\\' . $major . '\\VC\\Runtimes\\' . $registryArch;
        exec('reg query "' . $key . '" /reg:32 2>NUL', $output, $code);
        if($code !== 0){
            return null;
        }

        $installed = false;
        $version = null;
        foreach($output as $line){
            if(preg_match('/^\s*Installed\s+REG_DWORD\s+0x0*1\s*$/i', $line)){
                $installed = true;
            }
            elseif(preg_match('/^\s*Version\s+REG_SZ\s+v?([\d.]+)\s*$/i', $line, $m)){
                $version = $m[1];
            }
        }

        // An uninstall can leave the key behind with Installed set to 0.
        return $installed ? $version : null;
    }
}

/**
 * Makes a log entry and displays it to the user.
 *
 * @param integer $type Severity from 0 to 3 (inclusive) where 0 is for verbose messages, 1 is general, 2 is warning, and 3 is error.
 * Error logs can pause the program for an amount of time in seconds if the sleep-on-error argument is above 0.
 * @param string $message The message to be logged.
 * @param string $formattedMessage Optionally a formatted version of the message that will be printed instead of the original message.
 * The original message will still be saved.
 * @return void If mklog has an issue it will shout at the user.
 */
function mklog(int|string $type, string $message, string|bool $formattedMessage=''):void{
    //Convert old to new format if detected
    if(!is_int($type)){
        mklog(0, 'The following log used an outdated version of mklog()');

        $type = substr(strtolower($type), 0, 1);

        if($type === "e"){$type = 3;}
        elseif($type === "w"){$type = 2;}
        else{$type = 1;}

        if($formattedMessage === true){
            $type = 0;
        }
    }

    if(!is_string($formattedMessage)){
        $formattedMessage = '';
    }

    //

    $type = min(max($type,0),3);

    $verboseloggingsetting = verboseLogging();

    if($type || $verboseloggingsetting){

        $prefix = date("Y-m-d_H:i:s:") . substr(floor(microtime(true)*1000), -3) . ": " . ["Verbose","General","Warning","Error"][$type] . ": ";

        $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2);
        if(isset($trace[1]['class'])){
            $prefix .= $trace[1]['class'] . ': ';
        }

        $cliFormatterExists = class_exists('cli_formatter');

        //Display log
        $colour = "normal";
        if($type && $verboseloggingsetting){
            $colour = "light_green";
        }
        if($type === 2){$colour = "yellow";}
        if($type === 3){$colour = "red";}

        if(!empty($formattedMessage)){
            echo $prefix . $formattedMessage . "\n";
        }
        elseif($colour !== "normal" && $cliFormatterExists){
            echo cli_formatter::formatLine($prefix . $message, $colour);
        }
        else{
            echo $prefix . $message . "\n";
        }

        if(is_dir('logs')){
            //Write files
            $stream = fopen('logs/latest.log','a');
            if(!$stream){
                echo "Error: Unable to open latest.log\n";
            }
            elseif(!fwrite($stream, $prefix . $message . "\n")){
                echo "Error: Unable to write to latest.log\n";
            }
            elseif(!fclose($stream)){
                echo "Error: Unable to save latest.log\n";
            }

            $stream = fopen('logs/log-' . date("Y-m") . '.txt','a');
            if(!$stream){
                echo "Error: Unable to open logs file\n";
            }
            elseif(!fwrite($stream, $prefix . $message . "\n")){
                echo "Error: Unable to write to logs file\n";
            }
            elseif(!fclose($stream)){
                echo "Error: Unable to save logs file\n";
            }
        }
    }

    if($type === 3){
        if(isset($cliFormatterExists) && $cliFormatterExists){
            cli_formatter::ding();
        }
        if(is_int($GLOBALS['arguments']['sleep-on-error'] ?? null)){
            sleep(max($GLOBALS['arguments']['sleep-on-error'], 0));
        }
    }
}
/**
 * Gets weather verbose-logging is enabled.
 *
 * @return boolean Weather verbose-logging is enabled.
 */
function verboseLogging():bool{
    if(isset($GLOBALS['arguments']['verbose-logging'])){
        if($GLOBALS['arguments']['verbose-logging']){
            return true;
        }
    }
    if(isset($GLOBALS['fileArguments']['verbose-logging'])){
        if($GLOBALS['fileArguments']['verbose-logging']){
            return true;
        }
    }
    return false;
}
/**
 * Returns a shell ready arguments string to preserve start arguments when restarting the program.
 *
 * @return string The shell escaped arguments.
 */
function argsString():string{
    global $argv;
    return implode(' ', array_map('cmd::arg', array_slice($argv, 1)));
}
/**
 * Downloads a CA bundle for curl from https://curl.se/ca/cacert.pem using file_get_contents.
 * @param string $destPath The path to put the certificate file.
 * @return bool Indicates success.
 */
function downloadCaBundle(string $destPath):bool{
    $data = @file_get_contents('https://curl.se/ca/cacert.pem');

    if(!is_string($data)){
        mklog(2, "Failed to download CA bundle.");
        return false;
    }

    if(strlen($data) < 100000 || !str_contains($data, '-----BEGIN CERTIFICATE-----')){
        mklog(2, "Downloaded file does not look like a valid CA bundle.");
        return false;
    }

    return (bool) @file_put_contents($destPath, $data);
}
/**
 * Checks weather an extension is loaded, and enables it if not allready loaded.
 *
 * @param string $extension The extension to check.
 * @return boolean True if the extension was allready loaded, false otherwise.
 */
function extension_ensure(string $extension):bool{
    return extensions::ensure($extension);
}