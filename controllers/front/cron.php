<?php
/**
 * Tarea programada: envía los recordatorios de las cuotas próximas a vencer.
 * La dirección, con su token, está en la configuración del módulo.
 *
 * @author josra
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class PagoSuscriekpCronModuleFrontController extends ModuleFrontController
{
    /** También con la tienda en mantenimiento */
    protected function displayMaintenancePage()
    {
    }

    public function postProcess()
    {
        header('Content-Type: text/plain; charset=utf-8');
        header('X-Robots-Tag: noindex');

        if (!hash_equals($this->module->getCronToken(), (string) Tools::getValue('token'))) {
            header('HTTP/1.1 403 Forbidden');
            die('Token incorrecto: copia la dirección completa desde la configuración del módulo.');
        }

        $result = SubscriptionPayment::sendDueReminders();
        die('Recordatorios enviados: ' . $result['sent'] . '. Con error: ' . $result['failed'] . '.');
    }
}
