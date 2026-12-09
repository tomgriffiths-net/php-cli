<?php
if(php_sapi_name() !== "cli"){
    echo "This script can only be run from the command line.\n";
    exit;
}

if(PHP_VERSION_ID < 80000){
    echo "ERROR: PHP Version 8 or newer is required to run PHP-CLI\n";
    sleep(10);
    exit;
}
if(PHP_VERSION_ID < 80400){
    echo "Warning: PHP Version 8.4 or newer is recommended\n";
}

if(!in_array(PHP_OS_FAMILY, ['Windows','Linux'])){
    echo "This can only be run on Windows and some Linux distributions.\n";
    exit;
}

echo "Loading resources.\n";
require_once 'resources.php';

//Logs setup
if(!is_dir('logs')){
    if(!mkdir('logs',0777)){
        echo "Error: Unable to create logs directory\n";
    }
}
if(is_file('logs/latest.log')){
    if(!unlink('logs/latest.log')){
        echo "Warning: Unable to delete old latest.log\n";
    }
}

//Start args

mklog(1,'Reading start arguments');

if(!isset($fileArguments)){
    $fileArguments = [];
}
if(!is_array($fileArguments) || array_is_list($fileArguments)){
    mklog(2,'Unknown fileArguments configuration, ignoring all');
    $fileArguments = [];
}

$arguments = (function():array{
    global $argv;
    global $fileArguments;

    //Set default arguments
    $defaultArguments = [
        'verbose-logging' => false,
        'use-file-as-input' => false,
        'file-as-input-delay' => 10,
        'no-loop' => false,
        'command' => false,
        'json-read-cache-timeout' => 1,
        'json-url-read-cache-timeout' => 5,
        'check-syntax' => false,
        'sleep-on-error' => 0
    ];

    $lineArguments = [];
    //Check if there is an even number of arguments as the first argument is the filename
    $argvCount = count($argv);
    if($argvCount %2 === 0){
        //Ignore arguments if even number of arguments (extra arguments number is arguments -1 as first argument is filename)
        mklog(2, 'Missmach in arguments provided via commandline, ignoring last item');

        //Pretend odd item does not exist
        $argvCount--;
    }
    
    //Go through each provided command line argument
    for($i = 1; $i < $argvCount; $i++){
        //Pair up every other argument to the argument after it e.g. <arg1> <arg1value> <arg2> <arg2value>
        $lineArguments[$argv[$i]] = $argv[$i+1];
        $i++;
    }
    //Go through every command line argument
    foreach($lineArguments as $lineArgumentName => $lineArgumentValue){
        $lineArguments[$lineArgumentName] = data_types::convert_string($lineArgumentValue);
    }

    //Now there are three argument arrays that will be overritten by the array after it: defaultArguments, fileArguments, lineArguments

    $arguments = [];
    //Go through every known argument
    foreach($defaultArguments as $defaultArgumentName => $defaultArgumentValue){
        //Initially set argument value to default value
        $arguments[$defaultArgumentName] = $defaultArgumentValue;
        //Check if file argument for current argument is set
        if(isset($fileArguments[$defaultArgumentName])){
            //Overwrite argument value
            $arguments[$defaultArgumentName] = $fileArguments[$defaultArgumentName];
        }
        //Check if command line argument for current argument is set
        if(isset($lineArguments[$defaultArgumentName])){
            //Overwrite argument value
            $arguments[$defaultArgumentName] = $lineArguments[$defaultArgumentName];
        }
        
        //Log stuff
        if(verboseLogging()){
            if(is_bool($arguments[$defaultArgumentName])){
                $currentArgumentLogValue = $arguments[$defaultArgumentName] ? "true" : "false";
            }
            else{
                $currentArgumentLogValue = $arguments[$defaultArgumentName];
            }

            $type = gettype($arguments[$defaultArgumentName]);

            $colors = ["boolean"=>"light_blue", "integer"=>"light_green", "double"=>"light_green", "string"=>"light_red"];
            $color = false;
            if(isset($colors[$type])){
                $color = $colors[$type];
            }

            $defaultArgumentNameFormatted = cli_formatter::formatLine($defaultArgumentName, "white", false, false);
            $currentArgumentLogValueFormatted = cli_formatter::formatLine($currentArgumentLogValue, $color, false, false);
            $typeFormatted = cli_formatter::formatLine($type, "white", false, false);

            mklog(
                0,
                'Argument ' . $defaultArgumentName . ' is set to ' . $currentArgumentLogValue . ' with data type of ' . $type,
                $color ? 'Argument ' . $defaultArgumentNameFormatted . ' is set to ' . $currentArgumentLogValueFormatted . ' with data type of ' . $typeFormatted : ''
            );
        }
    }

    return $arguments;
})();

unset($fileArguments);

//Init stuff

if(is_admin::check()){
    mklog(1,"Starting with administrator permissions");
}

settings::init();

echo "\033]0;PHP-CLI: " . getcwd() . "\007";

require_once 'main.php';