
<?php

echo '<h3>CEK LOKASI CONFIG AIM CRM</h3>';

echo 'Lokasi login.php:<br>';
echo __DIR__;

echo '<hr>';

$config = __DIR__ . '/config/config.php';

echo 'Lokasi config yang dicari:<br>';
echo $config;

echo '<hr>';

if (file_exists($config)) {
    echo '<h2 style="color:green">FILE CONFIG DITEMUKAN</h2>';
} else {
    echo '<h2 style="color:red">FILE CONFIG TIDAK DITEMUKAN</h2>';
}

?>