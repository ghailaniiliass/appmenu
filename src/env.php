<?php
declare(strict_types=1);
// Load server-side secrets from the project-root .env only when PHP-FPM/CLI has
// not already injected them. Keep the file outside public/ and out of Git.
$file=dirname(__DIR__).'/.env';
if(is_file($file)&&is_readable($file)){
    $values=parse_ini_file($file,false,INI_SCANNER_RAW);
    if(is_array($values))foreach($values as $key=>$value){
        if(!preg_match('/^[A-Z][A-Z0-9_]*$/',(string)$key)||getenv((string)$key)!==false)continue;
        $value=(string)$value;putenv($key.'='.$value);$_ENV[$key]=$value;
    }
}
