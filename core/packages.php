<?php
pkgmgr::init();

/**
 * The package manager.
 */
class pkgmgr{
    private static $packageCount = 0;
    private static $packageInitCount = 0;
    private static $packages = [];
    private static $preloadedClasses = [];
    private static $curlHandle = null;
    private static $authenticated = null;

    /**
     * @internal
     */
    public static function command(string $line):void{
        $command = cli::parseLine($line);
        $action = $command['args'][0] ?? '';

        if($action === "list"){
            $columnNames["Package ID"] = 25;
            $columnNames["Package Name"] = 35;
            $columnNames["Version"] = 8;
            if(in_array("desc", $command['options'])){
                $columnNames["Package Description"] = 40;
            }
            if(in_array("deps", $command['options'])){
                $columnNames["Package Dependencies"] = 40;
            }

            $rowsData = array();
            foreach(self::$packages as $packageId => $packageInfo){
                $rowData = array();
                $rowData[] = $packageId;
                $rowData[] = $packageInfo['name'];
                $rowData[] = $packageInfo['version'];

                if(in_array("desc", $command['options'])){
                    $rowData[] = $packageInfo['description'];
                }
                if(in_array("deps", $command['options'])){
                    $dependencyIds = array_column($packageInfo['dependencies'], 'id');
                    sort($dependencyIds);
                    $rowData[] = count($dependencyIds) . (empty($dependencyIds) ? "" : ": " . implode(", ", $dependencyIds));
                }

                $rowsData[] = $rowData;
            }
            echo commandline_list::table($columnNames,$rowsData);
        }
        elseif($action === "install"){
            array_shift($command['args']);
            if(empty($command['args'])){
                echo "Package id not specified\n";
            }
            foreach($command['args'] as $package){
                $parts = explode("-", $package);
                $packageId = $parts[0];
                $version = $parts[1] ?? null;

                if($packageId === "php_cli"){
                    continue;
                }
                if(!in_array("overwrite", $command['options']) && self::isPackageDownloaded($packageId)){
                    echo "Package $packageId is already downloaded\n";
                    continue;
                }
                if(!self::downloadPackage($packageId, $version)){
                    echo "Failed to download package $packageId-$version\n";
                }
            }
        }
        elseif($action === "update"){
            array_shift($command['args']);
            if(!self::updatePackages($command['args'])){
                echo "Failed to update all packages\n";
            }
        }
        elseif($action === "login"){
            if(!isset($command['args'][1])){
                echo "Username not specified\n";
                return;
            }
            if(!isset($command['args'][2])){
                echo "Password not specified\n";
                return;
            }

            if(!self::authenticate($command['args'][1], $command['args'][2])){
                echo "Failed to authenticate\n";
                return;
            }

            echo "Authenticated\n";
        }
        else{
            echo "Usage: pkgmgr list [-desc] [-deps] | install <package>[-version] [-overwrite] | update [package ...] | login <username> <password>\n";
        }
    }
    /**
     * @internal
     */
    public static function init():void{
        self::$preloadedClasses = get_declared_classes();

        if(!is_dir('packages')){
            if(!mkdir('packages',0777,true)){
                mklog(3,'Failed to create packages directory');
            }
        }
        
        foreach(glob('packages/*', GLOB_ONLYDIR) ?: [] as $dir){
            $package = basename($dir);
            if(!class_exists($package)){//Other packages may have loaded package as a dependency
                if(!self::loadPackage($package)){
                    mklog(3,'Unable to load package ' . $package);
                }
            }
        }
        
        mklog(1,'Loaded ' . self::$packageCount . ' packages, ' . self::$packageInitCount . ' initialized');
    }

    /**
     * Loads a package.
     *
     * @param string $packageId The id of the package to be loaded.
     * @return boolean Indicates success.
     */
    public static function loadPackage(string $packageId):bool{
        if(!self::isValidPackageId($packageId)){
            mklog(2, 'Invalid package id');
            return false;
        }
        
        if(in_array($packageId, self::$preloadedClasses) || $packageId === "php_cli"){
            return true;
        }

        mklog(0, 'Loading package ' . $packageId);

        if(class_exists($packageId) || isset(self::$packages[$packageId])){
            mklog(0,'Package ' . $packageId . ' is allready loaded');
            return true;
        }

        $info = self::localPackageInfo($packageId);
        if(!is_array($info)){
            mklog(3, 'Failed to get package info while loading package ' . $packageId);
            return false;
        }

        if(isset($info['minCliVersion'])){
            if(version_compare(PHP_CLI_VERSION, $info['minCliVersion'], "<")){
                mklog(3, "Failed to load package $packageId because it requires PHP-CLI version " . $info['minCliVersion'] . " or higher");
                return false;
            }
        }
        if(isset($info['minPhpVersion'])){
            if(version_compare(phpversion(), $info['minPhpVersion'], "<")){
                mklog(3, "Failed to load package $packageId because it requires PHP version " . $info['minPhpVersion'] . " or higher");
                return false;
            }
        }
        if(isset($info['operatingSystems']) && !empty($info['operatingSystems'])){
            if(!sysenv::matches($info['operatingSystems'])){
                mklog(3, "Failed to load package $packageId because it is not compatible with your detected operating system");
                return false;
            }
        }
        if(isset($info['architectures']) && !empty($info['architectures'])){
            $systemArch = sysenv::architecture();
            $matchFound = false;
            foreach($info['architectures'] as $arch){
                if($systemArch === $arch){
                    $matchFound = true;
                    break;
                }
            }

            if(!$matchFound){
                mklog(3, "Failed to load package $packageId because it is not compatible with your detected system architecture");
                return false;
            }
        }

        // Only the dependencies that pass these checks are loaded below, an optional one that is missing or too old is left out.
        $dependenciesToLoad = [];
        foreach($info['dependencies'] as $dependency){
            if(in_array($dependency['id'], self::$preloadedClasses) || $dependency['id'] === "php_cli"){
                continue;
            }

            $localDependencyInfo = self::localPackageInfo($dependency['id']);
            if(!is_array($localDependencyInfo)){
                if($dependency['optional'] ?? false){
                    mklog(0, "Optional dependency " . $dependency['id'] . " for $packageId is not installed");
                    continue;
                }
                mklog(3, "Failed to load package $packageId because one of its dependencies (" . $dependency['id'] . ") is not installed");
                return false;
            }

            if(version_compare($localDependencyInfo['version'], $dependency['min'], "<")){
                if($dependency['optional'] ?? false){
                    mklog(2, "Optional dependency " . $dependency['id'] . " for $packageId is below the minimum version " . $dependency['min'] . ", so $packageId will run without it");
                    continue;
                }
                mklog(3, "Failed to load package $packageId because one of its dependencies (" . $dependency['id'] . ") is installed but is below the minimum required version");
                return false;
            }

            $dependenciesToLoad[] = $dependency;
        }
        foreach($dependenciesToLoad as $dependency){
            if(!self::loadPackage($dependency['id'])){
                if($dependency['optional'] ?? false){
                    mklog(0, "Optional dependency " . $dependency['id'] . " for $packageId failed to load");
                    continue;
                }
                mklog(3, "Failed to load package $packageId because one of its dependencies (" . $dependency['id'] . ") failed to load");
                return false;
            }
        }

        if(!is_file($info['dir'] . "/main.php")){
            mklog(3, "Failed to load package $packageId because its missing its main.php file");
            return false;
        }

        if($GLOBALS['arguments']['check-syntax']){
            if(!self::isPhpFileSyntaxOk($info['dir'] . "/main.php")){//slow
                mklog(3, "Failed to load package $packageId because its main.php file has invalid syntax");
                return false;
            }
        }

        include_once $info['dir'] . "/main.php";
        self::$packageCount++;
        self::$packages[$packageId] = $info;

        if(method_exists($packageId, "init")){
            mklog(1, "Running init for package $packageId");
            $initReturn = null;
            try{
                $initReturn = $packageId::init();
                self::$packageInitCount++;
            }
            catch(Throwable $throwable){
                mklog(3, "Failed to run init for package $packageId (" . substr($throwable,0,strpos($throwable,"\n")) . ")");
                return false;
            }

            if(is_bool($initReturn)){
                if($initReturn === false){
                    mklog(3, "Package $packageId reported an unsuccessful init");
                    return false;
                }
            }
        }

        return true;
    }
    /**
     * Downloads a package.
     *
     * @param string $packageId The id of the package to download.
     * @param string|null $version The version to download or false, which makes it download the latest version.
     * @param boolean $getDependencies Weather to also download the packages dependencies.
     * @param boolean $load Weather to load the package after it has been downloaded.
     * @return boolean Indicates success.
     */
    public static function downloadPackage(string $packageId, ?string $version=null, bool $getDependencies=true, bool $load=true):bool{
        if(!self::isValidPackageId($packageId)){
            mklog(2, "Invalid package id $packageId");
            return false;
        }

        // Asked for the latest version (pkgmgr update, or install without a version) rather than a particular one.
        $latestWanted = !is_string($version);
        if($latestWanted){
            $mainInfo = self::onlinePackageInfo($packageId);
            if(!is_array($mainInfo) || !isset($mainInfo['latestVersion']['version'])){
                mklog(3, "Failed to get latest version info for package $packageId");
                return false;
            }
            $version = $mainInfo['latestVersion']['version'];
        }

        if(!self::isValidVersion($version)){
            mklog(2, "Invalid package version $version");
            return false;
        }

        // PHP-CLI is not in the packages folder, its version is the running one.
        $installedVersion = ($packageId === "php_cli") ? PHP_CLI_VERSION : (self::localPackageInfo($packageId)['version'] ?? null);
        // Updating never goes back to an older version: a newer one installed by hand (not published yet) is kept.
        // A particular version asked for (pkgmgr install <package>-<version> -overwrite) is still installed, older or not.
        $keepNewer = $latestWanted && is_string($installedVersion) && self::isValidVersion($installedVersion) && version_compare($installedVersion, $version, '>');
        if($installedVersion === $version || $keepNewer){
            mklog(1, $keepNewer
                ? "The installed version of $packageId ($installedVersion) is newer than the latest published one ($version), keeping it"
                : "The installed version of $packageId already matches");
            // Its dependencies are still installed or updated if they need to be, as the installed version lists them
            // (a newer version than the published one can need packages, or versions of them, the published one doesn't).
            if($getDependencies && $packageId !== "php_cli"){
                self::getDependencies($packageId, (string) $installedVersion, self::localPackageInfo($packageId)['dependencies'] ?? []);
            }
            return true;
        }

        $info = self::packageVersionInfo($packageId, $version);
        if(!is_array($info)){
            mklog(3, "Failed to get version info for package $packageId-$version");
            return false;
        }

        $downloadFile = 'temp/pkgmgr/downloads/' . $packageId . '-' . round(microtime(true)*1000) . '.zip';
        mklog(1, "Downloading package $packageId-$version");

        if(!downloader::downloadFile($info['downloadUrl'], $downloadFile)){
            mklog(3, "Failed to download zip file for package $packageId-$version from " . $info['downloadUrl']);
            return false;
        }

        // Check the whole zip before anything changes: no dependencies are installed and no old files are deleted for a bad download.
        $zip = new ZipArchive;
        // CHECKCONS refuses zips that are cut off or structurally broken.
        if($zip->open($downloadFile, ZipArchive::CHECKCONS) !== true){
            mklog(3, "Failed to download a valid zip file for package $packageId-$version");
            @unlink($downloadFile);
            return false;
        }

        if(!self::isZipIntact($zip)){
            mklog(3, "The $packageId-$version zip file is damaged, not installing it");
            $zip->close();
            @unlink($downloadFile);
            return false;
        }

        // Only delete the running core (below) when the zip really contains a new one.
        if($packageId === "php_cli" && ($zip->locateName('cli.php') === false || ($zip->locateName('core/start.php') === false && $zip->locateName('core\\start.php') === false))){
            mklog(3, "The php_cli-$version zip does not contain PHP-CLI, not updating");
            $zip->close();
            @unlink($downloadFile);
            return false;
        }

        if($getDependencies){
            self::getDependencies($packageId, $version, $info['dependencies'] ?? []);
        }

        if($packageId === "php_cli"){
            // Removes files the new version no longer has. This run carries on with the code already in memory.
            // If it fails part way, carry on: the extract below puts every file back.
            if(!files::deleteFolder('core')){
                mklog(2, "Could not remove every old core file, some may be left over");
            }
        }
        else{
            if(is_dir('packages/' . $packageId . '/files')){
                if(!files::deleteFolder('packages/' . $packageId . '/files')){
                    mklog(2, "Failed to remove old files directory for package $packageId");
                }
            }

            files::ensureFolder('packages/' . $packageId);
        }

        mklog(0, "Unpacking zip for $packageId-$version");
        if(!self::extractZip($zip, ($packageId === "php_cli" ? "." : "packages/$packageId"))){
            mklog(3, "Failed to extract contents from package $packageId-$version zip file");
            $zip->close();
            return false;
        }

        $zip->close();

        // Before the php_cli restart below, which exits, so its download doesn't pile up in temp.
        if(!unlink($downloadFile)){
            mklog(0,'Unable to delete temporary download file ' . $downloadFile);
        }

        if($packageId === "php_cli"){
            mklog(1, "Restarting php_cli to apply update");
            cli::run("cli reload");
            exit;
        }

        if(!json::writeFile('packages/' . $packageId . '/information.json', $info, true)){
            mklog(3,'Unable to write information file for package ' . $packageId);
            return false;
        }

        if($load){
            mklog(1, "Loading " . $packageId);
            return self::loadPackage($packageId);
        }

        mklog(1, 'Please restart PHP-CLI for the update to apply');
        return true;
    }
    /**
     * Installs a package's dependencies that aren't installed, and updates those older than it needs.
     * Optional ones are only updated, not installed.
     *
     * @param string $packageId The package they are for, for the log.
     * @param string $version Its version, for the log.
     * @param array $dependencies Its dependencies, from its information (['id', 'min', 'optional']).
     */
    private static function getDependencies(string $packageId, string $version, array $dependencies):void{
        mklog(0, 'Downloading dependencies for package ' . $packageId);

        foreach($dependencies as $dependency){
            if(!is_array($dependency) || !is_string($dependency['id'] ?? null)){
                continue;
            }
            $min = is_string($dependency['min'] ?? null) ? $dependency['min'] : "0.0.0";
            $localDependencyInfo = self::localPackageInfo($dependency['id']);
            if(is_array($localDependencyInfo)){
                if(version_compare($localDependencyInfo['version'], $min, ">=")){
                    continue;
                }
            }
            elseif($dependency['optional'] ?? false){
                // Optional dependencies are only updated, not installed.
                continue;
            }

            if(!self::downloadPackage($dependency['id'])){
                mklog(3, "Failed to download dependency " . $dependency['id'] . "-" . $min . " for package $packageId-$version");
            }
            elseif(version_compare(self::localPackageInfo($dependency['id'])['version'] ?? "0.0.0", $min, "<")){
                // The newest published version is older than this package needs (one not published yet).
                mklog(2, $packageId . "-" . $version . " needs " . $dependency['id'] . " " . $min . " or newer, which isn't published yet, install it by hand");
            }
        }
    }
    /**
     * Updates specified packages or all packages.
     * @param array $packages A list of package ids or all packages when empty. The .noupdate file is only respected when $packages is empty.
     * @return bool Weather all packages are updated, stops on failure.
     */
    public static function updatePackages(array $packages=[]):bool{
        if(empty($packages)){
            $packagePaths = glob('packages/*/information.json');
            if(!is_array($packagePaths)){
                mklog(2, 'Unable to read packages folder');
                return false;
            }
            foreach($packagePaths as $packagePath){
                $packageDir = dirname($packagePath);
                
                if(is_file($packageDir . "/.noupdate")){
                    continue;
                }
                $packages[] = basename($packageDir);
            }
        }

        // Updating PHP-CLI restarts it, so it goes last for the other packages to be updated first.
        $updateCore = in_array("php_cli", $packages, true);
        $packages = array_values(array_diff($packages, ["php_cli"]));
        if($updateCore){
            $packages[] = "php_cli";
        }

        foreach($packages as $package){
            // PHP-CLI itself is not in the packages folder.
            if($package !== "php_cli" && !self::isPackageDownloaded($package)){
                mklog(2, 'Cannot update package ' . $package . ' as it is not installed');
                return false;
            }

            if(!self::downloadPackage($package, null, true, false)){
                mklog(2, 'Failed to update package ' . $package);
                return false;
            }
        }

        return true;
    }
    /**
     * Checks weather a package is downloaded.
     * @param string $packageId The package id.
     * @return bool Weather the package is downloaded.
     */
    public static function isPackageDownloaded(string $packageId):bool{
        return self::isValidPackageId($packageId) && is_file("packages/$packageId/information.json") && is_file("packages/$packageId/main.php");
    }
    /**
     * Reads the main.php file in a package and checks for what classes it uses.
     *
     * @param string $packageId The id of the package.
     * @return array|false An estimation of the dependencies on success or false on failure.
     */
    public static function getPackageFileDependencies(string $packageId):?array{
        if(!self::isValidPackageId($packageId)){
            return null;
        }

        if(in_array($packageId, self::$preloadedClasses) || $packageId === "php_cli"){
            return [];
        }

        $file = 'packages/' . $packageId . '/main.php';
        if(!is_file($file)){
            return null;
        }

        $text = file_get_contents($file);
        if($text === false){
            mklog(2,'Unable to read package file ' . $file);
        }
        $offset = 0;
        $dependencies = [];
        while(true){
            $pos = strpos($text,"::",$offset);
            if($pos === false){
                break;
            }
            $pos2 = 1;
            while(true){
                $dependency = substr($text,$pos - $pos2,$pos2);
                if(preg_match("/^[a-zA-Z0-9_]+$/", $dependency) === 1){
                    $pos2++;
                }
                else{
                    break;
                }
            }
            $dependency = trim(substr($dependency,1));
            if(!in_array($dependency, self::$preloadedClasses) && $dependency !== "php_cli" && is_file('packages/' . $dependency . '/main.php')){
                $leftfromdependency = 1;
                $makedependency = true;
                while(true){
                    $firsttwochars = substr($text,$pos - $pos2 - $leftfromdependency,2);
                    if($firsttwochars === "//"){
                        $makedependency = false;
                        break;
                    }
                    elseif(strpos($firsttwochars,"\n") !== false){
                        break;
                    }
                    else{
                        $leftfromdependency++;
                    }
                }
                
                if($makedependency){
                    if(!in_array($dependency, $dependencies)){
                        $dependencies[] = $dependency;
                    }
                }
            }
            $offset = $pos+2;
        }

        return $dependencies;
    }
    /**
     * Checks if a string could be a valid package id, this does not check package existance.
     *
     * @param string $package The string to be tested.
     * @return boolean True if the string is valid, false otherwise.
     */
    public static function isValidPackageId(string $packageId):bool{
        return (strlen($packageId) > 2 && preg_match('/^[a-z_][a-z0-9_]*$/', $packageId));
    }
    /**
     * Checks weather a version string is in x.x.x format or not.
     * @param string $version The version string.
     * @return bool Weather the version string is valid.
     */
    public static function isValidVersion(string $version):bool{
        return (bool) preg_match('/^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)$/', $version);
    }
    /**
     * Gets package information from the configured packages api.
     * @param string $package The package to get info for.
     * @return null|array The info on success or null on failure.
     */
    public static function onlinePackageInfo(string $packageId):?array{
        if(!self::isValidPackageId($packageId)){
            return null;
        }

        $response = self::apiRequest(PHP_CLI_PKG_API_URL . "/php-cli/api/?function=packageInfo&package=$packageId");
        if(!is_string($response)){
            mklog(2, "Failed to contact packages api");
            return null;
        }

        $info = json_decode($response, true);
        if(!is_array($info) || !isset($info['id'])){
            mklog(2, "Getting online package info for $packageId failed with error: " . ($info['error'] ?? "Unknown error"));
            return null;
        }

        return $info;
    }
    /**
     * Gets version specific information for a package from online.
     * @param string $packageId The package id.
     * @param string $version The version of the package.
     * @return null|array The info on success or false on failure.
     */
    public static function packageVersionInfo(string $packageId, string $version):?array{
        if(!self::isValidPackageId($packageId) || !self::isValidVersion($version)){
            return null;
        }

        $response = self::apiRequest(PHP_CLI_PKG_API_URL . "/php-cli/api/?function=packageVersionInfo&package=$packageId&version=$version");
        if(!is_string($response)){
            mklog(2, "Failed to contact packages api");
            return null;
        }
        
        $info = json_decode($response, true);
        if(!is_array($info) || !isset($info['version'])){
            mklog(2, "Getting online package version info for $packageId failed with error: " . ($info['error'] ?? "Unknown error"));
            return null;
        }

        return $info;
    }
    /**
     * Gets the information for a local/installed package.
     * required data: id, version, author, name, dependencies.
     * optional data: minCliVersion, minPhpVersion, operatingSystems, architectures, globalName, description, creationTime, downloadTime. 
     * @param string $packageId The package id.
     * @return null|array The info on success or null on failure.
     */
    public static function localPackageInfo(string $packageId):?array{
        if(!self::isValidPackageId($packageId)){
            return null;
        }

        $infoFile = 'packages/' . $packageId . '/information.json';
        $phpMainFile = 'packages/' . $packageId . '/main.php';

        if(!is_file($infoFile) || !is_file($phpMainFile)){
            // Not installed is normal (e.g. checking an optional dependency), a package folder missing files is not.
            mklog(is_dir('packages/' . $packageId) ? 2 : 0, 'The package ' . $packageId . ' ' . (is_dir('packages/' . $packageId) ? 'has missing files' : 'is not installed'));
            return null;
        }

        $packageInfo = json::readFile($infoFile);
        if(!is_array($packageInfo)){
            mklog(2,'Unable to load information for package ' . $packageId);
            return null;
        }

        $packageInfo['dir'] = getcwd() . '/packages/' . $packageId;

        if(!self::isValidLocalPackageInfo($packageInfo)){
            mklog(2,'The package ' . $packageId . ' has invalid data');
            return null;
        }

        return $packageInfo;
    }
    /**
     * Tests weather local package info is valid.
     * required data: id, version, author, name, dependencies.
     * optional data: minCliVersion, minPhpVersion, operatingSystems, architectures, globalName, description, creationTime, downloadTime. 
     * @param mixed $info The package info to test.
     * @return bool Weather its valid info.
     */
    public static function isValidLocalPackageInfo(mixed $info):bool{
        if(!is_array($info)){
            return false;
        }

        if(!is_string($info['id'] ?? null) || !self::isValidPackageId($info['id'])){
            return false;
        }
        if(!is_string($info['version'] ?? null) || !self::isValidVersion($info['version'])){
            return false;
        }
        if(!is_string($info['author'] ?? null) || !preg_match('/^[a-z0-9_]{2,20}$/', $info['author'])){
            return false;
        }
        if(!is_string($info['name'] ?? null) || empty($info['name'])){
            return false;
        }
        if(!is_string($info['dir'] ?? null) || empty($info['dir'])){
            return false;
        }

        if(!is_array($info['dependencies'] ?? null)){
            return false;
        }
        foreach($info['dependencies'] as $dependency){
            if(!is_array($dependency)){
                return false;
            }
            if(!is_string($dependency['id'] ?? null) || !self::isValidPackageId($dependency['id'])){
                return false;
            }
            if(!is_string($dependency['min'] ?? null) || !self::isValidVersion($dependency['min'])){
                return false;
            }
            if(isset($dependency['optional']) && !is_bool($dependency['optional'])){
                return false;
            }
        }

        foreach(['minCliVersion', 'minPhpVersion'] as $thing){
            if(isset($info[$thing])){
                if(!is_string($info[$thing]) || !self::isValidVersion($info[$thing])){
                    return false;
                }
            }
        }
        foreach(['operatingSystems', 'architectures'] as $thing){
            if(isset($info[$thing])){
                if(!is_array($info[$thing]) || !array_is_list($info[$thing])){
                    return false;
                }
                foreach($info[$thing] as $item){
                    if(!is_string($item) || empty($item)){
                        return false;
                    }
                }
            }
        }
        foreach(['globalName', 'description', 'globalDescription'] as $thing){
            if(isset($info[$thing])){
                if(!is_string($info[$thing])){
                    return false;
                }
            }
        }
        foreach(['creationTime', 'downloadTime'] as $thing){
            if(isset($info[$thing])){
                if(!is_int($info[$thing]) || $info[$thing] < 0){
                    return false;
                }
            }
        }
        
        return true;
    }

    /**
     * Gets all the loaded packages and their versions.
     *
     * @return array
     */
    public static function getLoadedPackages():array{
        $return = [];
        foreach(self::$packages as $packageId => $packageInfo){
            $return[$packageId] = $packageInfo['version'];
        }
        return $return;
    }
    /**
     * Gets the download url for the latest thread safe x64 windows build of php from windows.php.net.
     *
     * @return string|false The url of the latest zip or false on failure.
     */
    public static function getLatestPhpUrl():string|false{
        $data = json::readFile('https://downloads.php.net/~windows/releases/releases.json');

        if(!is_array($data)){
            mklog(2,'Unable to read php releases information');
            return false;
        }
        
        //Major version search
        $currentVersion = "0";
        foreach($data as $version => $versionData){
            if(floatval($version) > floatval($currentVersion)){
                $currentVersion = $version;
            }
        }

        if(!isset($data[$currentVersion])){
            return false;
        }
        $data = $data[$currentVersion];

        //Type search
        $currentVersion = "";
        foreach($data as $version => $versionData){
            if(substr($version,0,3) === "ts-" && substr($version, -4) === "-x64"){
                $currentVersion = $version;
                break;
            }
        }

        if(!isset($data[$currentVersion])){
            return false;
        }
        $data = $data[$currentVersion];

        //Final check
        if(!isset($data['zip'])){
            return false;
        }
        if(!isset($data['zip']['path'])){
            return false;
        }

        return 'https://downloads.php.net/~windows/releases/' . $data['zip']['path'];
    }
    /**
     * Checks the syntax of a php file with php -l.
     *
     * @param string $file The php file to be checked.
     * @return boolean Weather the php file has valid syntax.
     */
    public static function isPhpFileSyntaxOk(string $file):bool{
        $output = shell_exec(cmd::arg(PHP_BINARY) . " -l " . cmd::arg($file) . " 2>&1");

        return str_contains($output, 'No syntax errors');
    }
    /**
     * Logs into the set api website.
     * @param string $uid The username to log into.
     * @param string $pwd The password for the username.
     * @return bool Weather the login was a success.
     */
    public static function authenticate(string $uid, string $pwd):bool{
        if(self::$authenticated){
            mklog(1, "You are already authenticated as " . self::$authenticated);
            return true;
        }

        $response = self::apiRequest(PHP_CLI_PKG_API_URL . "/api/?function=loginSubmit", ["uid"=>$uid, "pwd"=>$pwd]);
        if(!is_string($response)){
            mklog(2, "Failed to contact login endpoint");
            return false;
        }

        $result = json_decode($response, true);
        if(!is_array($result) || !isset($result['success'])){
            mklog(2, "Login endpoint returned unexpected data");
            return false;
        }

        if(!$result['success']){
            mklog(2, "Login endpoint returned an error: " . ($result['error'] ?? "Unknown error"));
            return false;
        }

        if(empty($result['useruid'] ?? "")){
            mklog(2, "Login endpoint did not provide a useruid");
            return false;
        }

        self::$authenticated = $result['useruid'];
        return true;
    }

    private static function apiRequest(string $url, ?array $postData=null, array $extraHeaders=[]):?string{
        if(self::$curlHandle === null){
            self::$curlHandle = curl_init();
            curl_setopt(self::$curlHandle, CURLOPT_COOKIEFILE, ''); // enable in-memory cookie engine
            curl_setopt(self::$curlHandle, CURLOPT_RETURNTRANSFER, true);
            curl_setopt(self::$curlHandle, CURLOPT_FOLLOWLOCATION, true);
        }

        curl_setopt(self::$curlHandle, CURLOPT_URL, $url);
        curl_setopt(self::$curlHandle, CURLOPT_HTTPHEADER, $extraHeaders);
        curl_setopt(self::$curlHandle, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt(self::$curlHandle, CURLOPT_TIMEOUT, 60);

        if($postData !== null){
            curl_setopt(self::$curlHandle, CURLOPT_POST, true);
            curl_setopt(self::$curlHandle, CURLOPT_POSTFIELDS, $postData);
        }
        else{
            curl_setopt(self::$curlHandle, CURLOPT_HTTPGET, true); // resets POST automatically
        }

        $response = curl_exec(self::$curlHandle);
        if(curl_errno(self::$curlHandle)){
            mklog(2, 'cURL error: ' . curl_error(self::$curlHandle));
            return null;
        }

        return $response;
    }
    /**
     * Extracts a zip into a folder. Paths written with backslashes (Windows PowerShell's Compress-Archive makes these)
     * become folders on every system, and paths that would end up outside the folder are refused.
     */
    private static function extractZip(ZipArchive $zip, string $destination):bool{
        if(!files::ensureFolder($destination)){
            return false;
        }

        for($i = 0; $i < $zip->numFiles; $i++){
            $name = $zip->getNameIndex($i);
            if(!is_string($name)){
                return false;
            }

            $relative = str_replace('\\', '/', $name);
            $isFolder = str_ends_with($relative, '/');
            $relative = trim($relative, '/');
            if($relative === ''){
                continue;
            }
            if(in_array('..', explode('/', $relative), true) || preg_match('#^[A-Za-z]:#', $relative) === 1){
                mklog(2, "Refusing to extract $name, it would be outside $destination");
                return false;
            }

            $target = $destination . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
            if($isFolder){
                if(!files::ensureFolder($target)){
                    return false;
                }
                continue;
            }

            if(!files::ensureFolder(dirname($target))){
                return false;
            }
            $stream = $zip->getStream($name);
            $out = @fopen($target, 'wb');
            if($stream === false || $out === false){
                if($stream !== false){
                    fclose($stream);
                }
                mklog(2, "Failed to extract $name");
                return false;
            }
            $copied = stream_copy_to_stream($stream, $out);
            fclose($stream);
            fclose($out);
            if($copied === false){
                mklog(2, "Failed to extract $name");
                return false;
            }
        }
        return true;
    }
    /**
     * Checks every file in a zip reads back with the size and CRC checksum the zip records for it.
     * extractTo() writes damaged files without reporting an error, so this runs first.
     */
    private static function isZipIntact(ZipArchive $zip):bool{
        for($i = 0; $i < $zip->numFiles; $i++){
            $stat = $zip->statIndex($i);
            $stream = ($stat === false) ? false : $zip->getStream($stat['name']);
            if($stream === false){
                return false;
            }

            $crc = hash_init('crc32b');
            $size = 0;
            while(!feof($stream)){
                $chunk = @fread($stream, 1048576);
                if($chunk === false){
                    fclose($stream);
                    return false;
                }
                hash_update($crc, $chunk);
                $size += strlen($chunk);
            }
            fclose($stream);

            // Most damage doesn't cause a read error, it just gives wrong or missing bytes, which only the checksum and size show.
            if($size !== $stat['size'] || hash_final($crc) !== sprintf('%08x', $stat['crc'])){
                return false;
            }
        }
        return true;
    }
}