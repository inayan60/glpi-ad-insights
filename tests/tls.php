<?php
// CLI-only option/endpoint checks. No TLS connection or private CA is used.
require dirname(__DIR__) . '/adconsulta/inc/service.php';
$count = 0;
foreach (['https://jenkins.example.invalid', 'https://other.example.test', 'https://192.0.2.10'] as $url) {
    $options = PluginAdconsultaService::tlsOptions($url);
    if ($options[CURLOPT_SSL_VERIFYPEER] !== true || $options[CURLOPT_SSL_VERIFYHOST] !== 2 || isset($options[CURLOPT_CAINFO])) {
        throw new RuntimeException('TLS must use strict system trust.');
    }
    $count++;
}
foreach (['', 'bad host', '../dc', 'dc.example.invalid:9389'] as $server) {
    putenv('ADCONSULTA_DIRECTORY_SERVER=' . $server);
    if (PluginAdconsultaService::directoryServer() !== '') throw new RuntimeException('Invalid endpoint accepted.');
    $count++;
}
putenv('ADCONSULTA_DIRECTORY_SERVER=dc.example.invalid');
if (PluginAdconsultaService::directoryServer() !== 'dc.example.invalid') throw new RuntimeException('Valid endpoint rejected.');
$count++;
echo 'TLS_AND_ENDPOINT_TESTS_PASS ' . $count . "\n";
