<?php
/**
 * Cálculo de cuotas, importes y correos del módulo.
 *
 * @author josra
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class PagosuscriekpHelper
{
    /**
     * Importe con formato de moneda. Tools::displayPrice() ya no existe en PrestaShop 9.
     */
    public static function formatPrice($amount, $id_currency = null)
    {
        $context = Context::getContext();
        $currency = $id_currency ? new Currency((int) $id_currency) : $context->currency;
        if (!Validate::isLoadedObject($currency)) {
            $currency = new Currency((int) Configuration::get('PS_CURRENCY_DEFAULT'));
        }

        if (method_exists('Tools', 'displayPrice')) {
            return Tools::displayPrice((float) $amount, $currency);
        }

        return Tools::getContextLocale($context)->formatPrice((float) $amount, $currency->iso_code);
    }

    public static function formatDate($date, $full = false)
    {
        if (!$date || strpos($date, '0000-00-00') === 0) {
            return '-';
        }

        return date($full ? 'd/m/Y H:i' : 'd/m/Y', strtotime($date));
    }

    /**
     * Cuotas de un plan aplicadas a un importe: los importes siempre suman el total,
     * porque la última cuota absorbe los céntimos del redondeo.
     *
     * @param array $installments filas de pagosuscriekp_plan_installment, en orden
     * @param float $total importe a repartir
     * @param string $order_date fecha del pedido
     *
     * @return array vacío si el plan no se puede aplicar a ese importe
     */
    public static function buildSchedule($installments, $total, $order_date)
    {
        $count = is_array($installments) ? count($installments) : 0;
        $total = round((float) $total, 2);
        if (!$count || $total <= 0) {
            return array();
        }

        $schedule = array();
        $assigned = 0;
        $previous = date('Y-m-d', strtotime($order_date));
        $start = $previous;
        $number = 0;

        foreach ($installments as $installment) {
            ++$number;
            $amount = $number == $count
                ? round($total - $assigned, 2)
                : round($total * (float) $installment['percent'] / 100, 2);
            if ($amount <= 0) {
                return array();
            }
            $assigned = round($assigned + $amount, 2);
            $previous = self::dueDate($installment, $start, $previous);

            $schedule[] = array(
                'installment_number' => $number,
                'amount' => $amount,
                'due_date' => $previous,
            );
        }

        return $schedule;
    }

    /**
     * Vencimiento de una cuota: X días después de la anterior, un día de cada mes
     * o un día y mes concretos (el próximo que llegue desde la compra).
     */
    protected static function dueDate($installment, $order_date, $previous)
    {
        $day = isset($installment['fixed_date_day']) ? (int) $installment['fixed_date_day'] : 0;

        if ($installment['date_type'] != 'fixed' || !$day) {
            return date('Y-m-d', strtotime($previous . ' +' . (int) $installment['days_after_purchase'] . ' days'));
        }

        $month = isset($installment['fixed_date_month']) ? (int) $installment['fixed_date_month'] : 0;
        if ($month) {
            $year = (int) date('Y', strtotime($order_date));
            $date = self::safeDate($year, $month, $day);

            return $date > $order_date ? $date : self::safeDate($year + 1, $month, $day);
        }

        $year = (int) date('Y', strtotime($previous));
        $current = (int) date('n', strtotime($previous));
        $date = self::safeDate($year, $current, $day);
        if ($date > $previous) {
            return $date;
        }

        return $current == 12 ? self::safeDate($year + 1, 1, $day) : self::safeDate($year, $current + 1, $day);
    }

    /** Si el mes no llega a ese día (31 de abril, 30 de febrero), el último del mes */
    protected static function safeDate($year, $month, $day)
    {
        $last = (int) date('t', mktime(0, 0, 0, $month, 1, $year));

        return sprintf('%04d-%02d-%02d', $year, $month, min($day, $last));
    }

    /**
     * Datos bancarios para los correos: con saltos HTML para la versión HTML y tal cual para la de texto.
     */
    public static function bankVars()
    {
        $owner = (string) Configuration::get('PAGOSUSCRIEKP_BANK_OWNER');
        $details = (string) Configuration::get('PAGOSUSCRIEKP_BANK_DETAILS');
        $address = (string) Configuration::get('PAGOSUSCRIEKP_BANK_ADDRESS');

        return array(
            '{bank_owner}' => $owner,
            '{bank_details}' => nl2br($details),
            '{bank_details_txt}' => $details,
            '{bank_address}' => nl2br($address),
            '{bank_address_html}' => $address !== '' ? '<p><strong>Dirección:</strong><br>' . nl2br($address) . '</p>' : '',
            '{bank_address_txt}' => $address !== '' ? "Dirección:\n" . $address : '',
        );
    }

    /**
     * Envía un correo del módulo al cliente del pedido.
     */
    public static function sendMail($template, $subject, $vars, $customer, $order)
    {
        $dir = _PS_MODULE_DIR_ . 'pagosuscriekp/mails/';
        $id_lang = (int) $order->id_lang;

        // Sin plantilla en el idioma del cliente, mejor el correo en español que ninguno
        $iso = Language::getIsoById($id_lang);
        if (!$iso || !file_exists($dir . $iso . '/' . $template . '.html')) {
            $id_es = (int) Language::getIdByIso('es');
            if ($id_es) {
                $id_lang = $id_es;
            }
        }

        $vars = array_merge(array(
            '{firstname}' => $customer->firstname,
            '{lastname}' => $customer->lastname,
            '{order_reference}' => $order->reference,
            '{year}' => date('Y'),
        ), $vars);

        $sent = Mail::Send(
            $id_lang,
            $template,
            $subject,
            $vars,
            $customer->email,
            $customer->firstname . ' ' . $customer->lastname,
            null,
            null,
            null,
            null,
            $dir,
            false,
            (int) $order->id_shop
        );

        if (!$sent) {
            PrestaShopLogger::addLog('pagosuscriekp: no se pudo enviar el correo ' . $template . ' del pedido ' . (int) $order->id, 2, null, 'Order', (int) $order->id, true);
        }

        return (bool) $sent;
    }
}
