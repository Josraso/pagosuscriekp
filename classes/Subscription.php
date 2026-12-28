<?php
/**
 * Clase Subscription
 * Gestiona las suscripciones
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class Subscription extends ObjectModel
{
    public $id_subscription;
    public $id_order;
    public $id_customer;
    public $id_product;
    public $id_product_attribute;
    public $status;
    public $date_add;
    public $date_upd;

    public static $definition = array(
        'table' => 'pagosuscriekp_subscription',
        'primary' => 'id_subscription',
        'fields' => array(
            'id_order' => array('type' => self::TYPE_INT, 'validate' => 'isUnsignedId', 'required' => true),
            'id_customer' => array('type' => self::TYPE_INT, 'validate' => 'isUnsignedId', 'required' => true),
            'id_product' => array('type' => self::TYPE_INT, 'validate' => 'isUnsignedId', 'required' => false),
            'id_product_attribute' => array('type' => self::TYPE_INT, 'validate' => 'isUnsignedId', 'required' => false),
            'status' => array('type' => self::TYPE_STRING, 'validate' => 'isString', 'required' => true),
            'date_add' => array('type' => self::TYPE_DATE, 'validate' => 'isDate'),
            'date_upd' => array('type' => self::TYPE_DATE, 'validate' => 'isDate'),
        ),
    );

    public function __construct($id = null)
    {
        parent::__construct($id);
    }

    /**
     * Obtener suscripción por ID de pedido
     */
    public static function getByOrderId($id_order)
    {
        $sql = 'SELECT id_subscription 
                FROM `' . _DB_PREFIX_ . 'pagosuscriekp_subscription` 
                WHERE id_order = ' . (int)$id_order;
        
        $id_subscription = Db::getInstance()->getValue($sql);
        
        if ($id_subscription) {
            return new Subscription($id_subscription);
        }
        
        return false;
    }

    /**
     * Obtener todas las suscripciones
     */
    public static function getAll($status = null)
    {
        $sql = 'SELECT * FROM `' . _DB_PREFIX_ . 'pagosuscriekp_subscription`';
        
        if ($status) {
            $sql .= ' WHERE status = "' . pSQL($status) . '"';
        }
        
        $sql .= ' ORDER BY date_add DESC';
        
        return Db::getInstance()->executeS($sql);
    }

    /**
     * Obtener suscripciones por cliente
     */
    public static function getByCustomer($id_customer)
    {
        $sql = 'SELECT * FROM `' . _DB_PREFIX_ . 'pagosuscriekp_subscription` 
                WHERE id_customer = ' . (int)$id_customer . '
                ORDER BY date_add DESC';
        
        return Db::getInstance()->executeS($sql);
    }

    /**
     * Obtener pagos de la suscripción
     */
    public function getPayments()
    {
        $sql = 'SELECT * FROM `' . _DB_PREFIX_ . 'pagosuscriekp_payment` 
                WHERE id_subscription = ' . (int)$this->id . '
                ORDER BY installment_number ASC, due_date ASC';
        
        return Db::getInstance()->executeS($sql);
    }

    /**
     * Crea las cuotas ya calculadas (ver PagosuscriekpHelper::buildSchedule)
     */
    public function createPayments($schedule)
    {
        foreach ($schedule as $installment) {
            $payment = new SubscriptionPayment();
            $payment->id_subscription = $this->id;
            $payment->installment_number = $installment['installment_number'];
            $payment->amount = $installment['amount'];
            $payment->due_date = $installment['due_date'];
            $payment->paid = 0;

            if (!$payment->add()) {
                return false;
            }
        }

        return count($schedule) > 0;
    }

    /** Moneda del pedido de la suscripción */
    public function getIdCurrency()
    {
        return (int)Db::getInstance()->getValue(
            'SELECT `id_currency` FROM `' . _DB_PREFIX_ . 'orders` WHERE `id_order` = ' . (int)$this->id_order
        );
    }

    /**
     * Cancelar suscripción
     */
    public function cancel()
    {
        $this->status = 'cancelled';
        return $this->update();
    }

    /**
     * Reactivar suscripción
     */
    public function reactivate()
    {
        $this->status = 'active';
        return $this->update();
    }

    /**
     * Verificar si todos los pagos están completados
     */
    public function isFullyPaid()
    {
        $sql = 'SELECT COUNT(*) as total, 
                SUM(CASE WHEN paid = 1 THEN 1 ELSE 0 END) as paid_count
                FROM `' . _DB_PREFIX_ . 'pagosuscriekp_payment` 
                WHERE id_subscription = ' . (int)$this->id;
        
        $result = Db::getInstance()->getRow($sql);
        
        return ($result['total'] > 0 && $result['total'] == $result['paid_count']);
    }

    /**
     * Obtener total de la suscripción
     */
    public function getTotalAmount()
    {
        $sql = 'SELECT SUM(amount) FROM `' . _DB_PREFIX_ . 'pagosuscriekp_payment` 
                WHERE id_subscription = ' . (int)$this->id;
        
        return (float)Db::getInstance()->getValue($sql);
    }

    /**
     * Obtener total pagado
     */
    public function getPaidAmount()
    {
        $sql = 'SELECT SUM(amount) FROM `' . _DB_PREFIX_ . 'pagosuscriekp_payment` 
                WHERE id_subscription = ' . (int)$this->id . '
                AND paid = 1';
        
        return (float)Db::getInstance()->getValue($sql);
    }

    /**
     * Obtener total pendiente
     */
    public function getPendingAmount()
    {
        return $this->getTotalAmount() - $this->getPaidAmount();
    }

    /**
     * Marcar como completamente pagada
     */
    public function markAsCompleted()
    {
        // Marcar todos los pagos como pagados
        if ($this->isFullyPaid()) {
            return true;
        }

        $payments = $this->getPayments();
        $now = date('Y-m-d H:i:s');
        
        foreach ($payments as $payment_data) {
            if (!$payment_data['paid']) {
                $payment = new SubscriptionPayment($payment_data['id_payment']);
                $payment->paid = 1;
                $payment->date_paid = $now;
                $payment->update();
            }
        }

        // Actualizar el estado del pedido
        $this->updateOrderPaymentStatus();
        $this->sendCompletionEmail();

        return true;
    }

    /**
     * Ajusta los pedidos al estado de las cuotas. Si un carrito se dividió en
     * varios pedidos, todos comparten referencia y se tratan juntos.
     */
    public function updateOrderPaymentStatus()
    {
        $order = new Order($this->id_order);
        if (!Validate::isLoadedObject($order)) {
            return false;
        }

        $id_pending = (int)Configuration::get('PAGOSUSCRIEKP_ORDER_STATE');
        $id_completed = (int)Configuration::get('PAGOSUSCRIEKP_COMPLETED_STATE');
        if (!$id_completed) {
            $id_completed = (int)Configuration::get('PS_OS_PAYMENT');
        }

        $fully_paid = $this->isFullyPaid();

        foreach (Order::getByReference($order->reference) as $item) {
            if ((int)$item->id_customer !== (int)$this->id_customer) {
                continue;
            }
            $current = (int)$item->getCurrentState();

            if (!$fully_paid) {
                // Se ha desmarcado una cuota de un pedido que ya constaba como completado
                if ($current === $id_completed && $id_pending) {
                    $item->setCurrentState($id_pending);
                }
                continue;
            }

            if ($current !== $id_completed) {
                $this->completeOrder($item, $current, $id_completed);
            }
        }

        return true;
    }

    /**
     * Última cuota pagada: el pedido pasa a "Pago completado" solo si aún no ha avanzado.
     * Un pedido en preparación, enviado, entregado, cancelado o reembolsado se queda como está.
     */
    private function completeOrder($order, $current, $id_completed)
    {
        $closed = array(
            (int)Configuration::get('PS_OS_CANCELED'),
            (int)Configuration::get('PS_OS_REFUND'),
        );
        if (in_array($current, $closed, true)) {
            return;
        }

        $state = new OrderState($current);
        if (!$state->paid && !$state->shipped && !$state->delivery) {
            // PrestaShop crea el pago y la factura con este cambio de estado
            $order->setCurrentState($id_completed);

            return;
        }

        // Los estados con "pagado" ya registran el pago; en uno propio sin esa marca, se registra aquí
        $rest = round((float)$order->total_paid - (float)$order->total_paid_real, 2);
        if (!$state->paid && $rest > 0) {
            $invoice = null;
            foreach ($order->getInvoicesCollection() as $item) {
                $invoice = $item;
                break;
            }
            $order->addOrderPayment($rest, 'Pago por suscripción', null, null, null, $invoice);
        }
    }

    /**
     * Obtener próximo pago pendiente
     */
    public function getNextPendingPayment()
    {
        $sql = 'SELECT * FROM `' . _DB_PREFIX_ . 'pagosuscriekp_payment` 
                WHERE id_subscription = ' . (int)$this->id . '
                AND paid = 0
                ORDER BY due_date ASC';
        
        return Db::getInstance()->getRow($sql);
    }

    /**
     * Obtener pagos vencidos
     */
    public function getOverduePayments()
    {
        $today = date('Y-m-d');
        
        $sql = 'SELECT * FROM `' . _DB_PREFIX_ . 'pagosuscriekp_payment` 
                WHERE id_subscription = ' . (int)$this->id . '
                AND paid = 0
                AND due_date < "' . pSQL($today) . '"
                ORDER BY due_date ASC';
        
        return Db::getInstance()->executeS($sql);
    }

    /**
     * Contar pagos pendientes
     */
    public function getPendingPaymentsCount()
    {
        $sql = 'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'pagosuscriekp_payment` 
                WHERE id_subscription = ' . (int)$this->id . '
                AND paid = 0';
        
        return (int)Db::getInstance()->getValue($sql);
    }

    /**
     * Contar pagos completados
     */
    public function getPaidPaymentsCount()
    {
        $sql = 'SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'pagosuscriekp_payment`
                WHERE id_subscription = ' . (int)$this->id . '
                AND paid = 1';

        return (int)Db::getInstance()->getValue($sql);
    }

    /**
     * Enviar email de suscripción completada
     */
    public function sendCompletionEmail()
    {
        $customer = new Customer($this->id_customer);
        $order = new Order($this->id_order);

        if (!Validate::isLoadedObject($customer) || !Validate::isLoadedObject($order)) {
            return false;
        }

        return PagosuscriekpHelper::sendMail(
            'subscription_completed',
            'Suscripción completada - Todos los pagos realizados',
            array(
                '{total_count}' => count($this->getPayments()),
                '{total_amount}' => PagosuscriekpHelper::formatPrice($this->getTotalAmount(), $order->id_currency),
                '{subscription_start_date}' => date('d/m/Y', strtotime($this->date_add)),
                '{completion_date}' => date('d/m/Y H:i'),
            ),
            $customer,
            $order
        );
    }
}
