<?php
function plugin_adconsulta_install()
{
    $directory = GLPI_DOC_DIR . '/_plugins/adconsulta';
    return is_dir($directory) || mkdir($directory, 0700, true);
}
function plugin_adconsulta_uninstall()
{
    // Preserve audit records and the server-side integration configuration.
    return true;
}
