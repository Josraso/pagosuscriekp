<?php
/**
 * Clase SubscriptionPayment
 * Gestiona los pagos individuales de una suscripción
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class SubscriptionPayment extends ObjectModel
{
    public $id_payment;
    public $id_subscription;
    public $installment_number;
    public $amount;
    public $due_date;
    public $paid;
    public $date_paid;
    public $id_order_payment;
    public $last_reminder_sent;
    public $date_add;

    public static $definition = array(
        'table' => 'pagosuscriekp_payment',
        'primary' => 'id_payment',
        'fields' => array(
            'id_subscription' => array('type' => self::TYPE_INT, 'validate' => 'isUnsignedId', 'required' => true),
            'installment_number' => array('type' => self::TYPE_INT, 'validate' => 'isUnsignedInt', 'required' => true),
            'amount' => array('type' => self::TYPE_FLOAT, 'validate' => 'isPrice', 'required' => true),
            'due_date' => array('type' => self::TYPE_DATE, 'validate' => 'isDate', 'required' => true),
            'paid' => array('type' => self::TYPE_BOOL, 'validate' => 'isBool'),
            'date_paid' => array('type' => self::TYPE_STRING, 'validate' => 'isDateFormat', 'required' => false),
            'id_order_payment' => array('type' => self::TYPE_INT, 'validate' => 'isUnsignedId', 'required' => false),
            'last_reminder_sent' => array('type' => self::TYPE_STRING, 'validate' => 'isDateFormat', 'required' => false),
            'date_add' => array('type' => self::TYPE_DATE, 'validate' => 'isDate'),
        ),
    );

    public function __construct($id = null)
    {
        parent::__construct($id);
    }

    /**
     * Marcar el pago como pagado. El pago del pedido se registra en PrestaShop
     * al completar todas las cuotas, no con cada una.
     */
    public function markAsPaid()
    {
        if (!Validate::isLoadedObject($this)) {
            return false;
        }
        if ($this->paid) {
            // Página recargada: ni se repite el correo ni se cambia la fecha
            return true;
        }

        $this->paid = 1;
        $this->date_paid = date('Y-m-d H:i:s');

        if (!$this->update()) {
            return false;
        }

        $this->sendPaymentConfirmationEmail();

        $subscription = new Subscription($this->id_subscription);
        $subscription->updateOrderPaymentStatus();
        if ($subscription->isFullyPaid()) {
            $subscription->sendCompletionEmail();
        }

        return true;
    }

    /**
     * Desmarcar como pagado
     */
    public function markAsUnpaid()
    {
        if (!Validate::isLoadedObject($this)) {
            return false;
        }

        $this->paid = 0;
        $this->date_paid = null;
        $this->id_order_payment = null;

        if (!$this->update()) {
            return false;
        }

        $subscription = new Subscription($this->id_subscription);
        $subscription->updateOrderPaymentStatus();

        return true;
    }

    /**
     * Verificar si el pago está vencido
     */
    public function isOverdue()
    {
        if ($this->paid) {
            return false;
        }

        $today = date('Y-m-d');
        return ($this->due_date < $today);
    }

    /**
     * Obtener días hasta el vencimiento
     */
    public function getDaysUntilDue()
    {
        $today = strtotime(date('Y-m-d'));
        $due = strtotime($this->due_date);
        
        $diff = $due - $today;
        return floor($diff / (60 * 60 * 24));
    }

    /**
     * Obtener pagos pendientes de una suscripción
     */
    public static function getPendingBySubscription($id_subscription)
    {
        $sql = 'SELECT * FROM `' . _DB_PREFIX_ . 'pagosuscriekp_payment` 
                WHERE id_subscription = ' . (int)$id_subscription . '
                AND paid = 0
                ORDER BY due_date ASC';
        
        return Db::getInstance()->executeS($sql);
    }

    /**
     * Obtener todos los pagos vencidos del sistema
     */
    public static function getAllOverdue()
    {
        $today = date('Y-m-d');
        
        $sql = 'SELECT p.*, s.id_customer, s.id_order, s.status as subscription_status
                FROM `' . _DB_PREFIX_ . 'pagosuscriekp_payment` p
                INNER JOIN `' . _DB_PREFIX_ . 'pagosuscriekp_subscription` s ON (p.id_subscription = s.id_subscription)
                WHERE p.paid = 0
                AND p.due_date < "' . pSQL($today) . '"
                AND s.status = "active"
                ORDER BY p.due_date ASC';
        
        return Db::getInstance()->executeS($sql);
    }

    /**
     * Cuotas que toca recordar: pendientes, que vencen dentro del plazo de aviso y sin
     * aviso enviado en ese plazo. Al ser un rango, si el cron falla un día se avisa al
     * siguiente. No entran las que ya nacieron dentro del plazo (la cuota inmediata):
     * el cliente acaba de recibirlas en el correo de confirmación.
     */
    public static function getPaymentsNeedingReminder($reminder_days)
    {
        $reminder_days = max(0, (int)$reminder_days);
        $today = date('Y-m-d');
        $limit = date('Y-m-d', strtotime('+' . $reminder_days . ' days'));

        $sql = 'SELECT p.`id_payment`
                FROM `' . _DB_PREFIX_ . 'pagosuscriekp_payment` p
                INNER JOIN `' . _DB_PREFIX_ . 'pagosuscriekp_subscription` s ON (p.id_subscription = s.id_subscription)
                WHERE p.paid = 0
                AND s.status = "active"
                AND p.due_date BETWEEN "' . pSQL($today) . '" AND "' . pSQL($limit) . '"
                AND DATEDIFF(p.due_date, p.date_add) > ' . $reminder_days . '
                AND (p.last_reminder_sent IS NULL
                    OR p.last_reminder_sent < DATE_SUB(p.due_date, INTERVAL ' . $reminder_days . ' DAY))
                ORDER BY p.due_date ASC';

        $rows = Db::getInstance()->executeS($sql);

        return is_array($rows) ? $rows : array();
    }

    /**
     * Envía los recordatorios que tocan. Se puede llamar las veces que se quiera:
     * cada cuota se avisa una sola vez.
     *
     * @return array enviados y fallidos
     */
    public static function sendDueReminders()
    {
        $result = array('sent' => 0, 'failed' => 0);
        foreach (self::getPaymentsNeedingReminder(Configuration::get('PAGOSUSCRIEKP_REMINDER_DAYS')) as $row) {
            $payment = new SubscriptionPayment((int)$row['id_payment']);
            ++$result[$payment->sendReminder() ? 'sent' : 'failed'];
        }

        return $result;
    }

    /**
     * Obtener estadísticas de pagos
     */
    public static function getStats()
    {
        $sql = 'SELECT 
                COUNT(*) as total_payments,
                SUM(CASE WHEN paid = 1 THEN 1 ELSE 0 END) as paid_count,
                SUM(CASE WHEN paid = 0 THEN 1 ELSE 0 END) as pending_count,
                SUM(amount) as total_amount,
                SUM(CASE WHEN paid = 1 THEN amount ELSE 0 END) as paid_amount,
                SUM(CASE WHEN paid = 0 THEN amount ELSE 0 END) as pending_amount
                FROM `' . _DB_PREFIX_ . 'pagosuscriekp_payment`';
        
        return Db::getInstance()->getRow($sql);
    }

    /**
     * Enviar recordatorio de pago
     */
    public function sendReminder()
    {
        if ($this->paid) {
            return false; // No enviar recordatorio si ya está pagado
        }

        $subscription = new Subscription($this->id_subscription);
        $customer = new Customer($subscription->id_customer);
        $order = new Order($subscription->id_order);

        if (!Validate::isLoadedObject($customer) || !Validate::isLoadedObject($order)) {
            return false;
        }

        $result = PagosuscriekpHelper::sendMail(
            'payment_reminder',
            'Recordatorio de pago - Cuota ' . $this->installment_number,
            array_merge(PagosuscriekpHelper::bankVars(), array(
                '{installment_number}' => $this->installment_number,
                '{amount}' => PagosuscriekpHelper::formatPrice($this->amount, $order->id_currency),
                '{due_date}' => date('d/m/Y', strtotime($this->due_date)),
            )),
            $customer,
            $order
        );

        if ($result) {
            // Actualizar fecha de último recordatorio enviado
            $this->last_reminder_sent = date('Y-m-d H:i:s');
            $this->update();
        }

        return $result;
    }

    /**
     * Enviar email de confirmación de pago
     */
    private function sendPaymentConfirmationEmail()
    {
        $subscription = new Subscription($this->id_subscription);
        $customer = new Customer($subscription->id_customer);
        $order = new Order($subscription->id_order);

        if (!Validate::isLoadedObject($customer) || !Validate::isLoadedObject($order)) {
            return false;
        }

        // Obtener datos de la suscripción para el email
        $payments = $subscription->getPayments();
        $paid_count = 0;
        $total_count = count($payments);
        $next_payment_date = null;

        foreach ($payments as $payment) {
            if ($payment['paid']) {
                $paid_count++;
            } elseif (!$next_payment_date && !$payment['paid']) {
                $next_payment_date = date('d/m/Y', strtotime($payment['due_date']));
            }
        }

        $pending_amount = $subscription->getPendingAmount();

        // Preparar HTML para próximo pago o completado
        if ($next_payment_date) {
            $next_payment_txt = 'Próximo pago: ' . $next_payment_date . "\nTe enviaremos un recordatorio antes de la fecha de vencimiento.";
            $next_payment_info = '<p><strong>📅 Próximo pago:</strong> ' . $next_payment_date . '</p>' .
                                '<p>Te enviaremos un recordatorio antes de la fecha de vencimiento.</p>';
        } else {
            $next_payment_txt = '¡Has completado todos los pagos de esta suscripción!';
            $next_payment_info = '<p style="color: #27ae60; font-weight: bold;">🎉 ¡Has completado todos los pagos de esta suscripción!</p>';
        }

        return PagosuscriekpHelper::sendMail(
            'payment_paid',
            'Pago confirmado - Cuota ' . $this->installment_number,
            array(
                '{installment_number}' => $this->installment_number,
                '{amount}' => PagosuscriekpHelper::formatPrice($this->amount, $order->id_currency),
                '{date_paid}' => date('d/m/Y H:i', strtotime($this->date_paid)),
                '{paid_count}' => $paid_count,
                '{total_count}' => $total_count,
                '{pending_amount}' => PagosuscriekpHelper::formatPrice($pending_amount, $order->id_currency),
                '{next_payment_info}' => $next_payment_info,
                '{next_payment_txt}' => $next_payment_txt,
            ),
            $customer,
            $order
        );
    }
}
