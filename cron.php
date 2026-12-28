<?php
/**
 * Recordatorios de cuotas para las tareas programadas creadas antes de la 1.1.0.
 * Para las nuevas, usa la dirección que sale en la configuración del módulo.
 *
 * No pide token: solo envía los avisos que tocan, una vez por cuota, y no muestra datos.
 *
 * @author josra
 */

require_once dirname(__FILE__) . '/../../config/config.inc.php';

if (!Module::isEnabled('pagosuscriekp')) {
    exit;
}

// Deja listos el idioma y la moneda para los correos
require_once dirname(__FILE__) . '/../../init.php';

$module = Module::getInstanceByName('pagosuscriekp');
if ($module) {
    $result = SubscriptionPayment::sendDueReminders();
    echo 'Recordatorios enviados: ' . $result['sent'] . '. Con error: ' . $result['failed'] . '.' . PHP_EOL;
}
