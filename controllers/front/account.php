<?php
/**
 * Controlador frontend para la cuenta del cliente - Mis suscripciones
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class PagoSuscriekpAccountModuleFrontController extends ModuleFrontController
{
    public $auth = true;
    public $authRedirection = 'my-account';
    public $ssl = true;

    public function __construct()
    {
        parent::__construct();
        $this->context = Context::getContext();
    }

    public function initContent()
    {
        parent::initContent();

        $id_customer = (int)$this->context->customer->id;

        // Obtener suscripciones del cliente
        $sql = 'SELECT s.*, o.reference as order_reference, o.id_currency
                FROM ' . _DB_PREFIX_ . 'pagosuscriekp_subscription s
                LEFT JOIN ' . _DB_PREFIX_ . 'orders o ON o.id_order = s.id_order
                WHERE s.id_customer = ' . (int)$id_customer . '
                ORDER BY s.date_add DESC';

        $subscriptions_data = Db::getInstance()->executeS($sql);

        $subscriptions = array();

        if ($subscriptions_data) {
            foreach ($subscriptions_data as $sub_data) {
                $subscription = new Subscription($sub_data['id_subscription']);
                $payments = $subscription->getPayments();

                // Nombre tal como se compró (el producto puede haber cambiado o no existir ya)
                $product_name = (string) Db::getInstance()->getValue(
                    'SELECT `product_name` FROM `' . _DB_PREFIX_ . 'order_detail`
                    WHERE `id_order` = ' . (int) $sub_data['id_order'] . ' ORDER BY `id_order_detail` ASC'
                );
                $id_currency = (int) $sub_data['id_currency'];

                $paid_count = 0;
                $pending_count = 0;
                foreach ($payments as $payment) {
                    if ($payment['paid']) {
                        $paid_count++;
                    } else {
                        $pending_count++;
                    }
                }

                $total_amount = $subscription->getTotalAmount();
                $paid_amount = $subscription->getPaidAmount();
                $percentage = $total_amount > 0 ? round(($paid_amount / $total_amount) * 100) : 0;

                // Formatear fechas y precios
                $date_add_formatted = date('d/m/Y', strtotime($subscription->date_add));

                $payments_formatted = array();
                foreach ($payments as $payment) {
                    $payments_formatted[] = array(
                        'installment_number' => $payment['installment_number'],
                        'amount' => $payment['amount'],
                        'amount_formatted' => PagosuscriekpHelper::formatPrice($payment['amount'], $id_currency),
                        'due_date' => $payment['due_date'],
                        'due_date_formatted' => date('d/m/Y', strtotime($payment['due_date'])),
                        'paid' => $payment['paid'],
                        'paid_date' => $payment['date_paid'],
                        'paid_date_formatted' => $payment['date_paid'] ? date('d/m/Y', strtotime($payment['date_paid'])) : null
                    );
                }

                $subscriptions[] = array(
                    'subscription' => $subscription,
                    'order_reference' => $sub_data['order_reference'],
                    'product_name' => $product_name,
                    'date_add_formatted' => $date_add_formatted,
                    'payments' => $payments_formatted,
                    'paid_count' => $paid_count,
                    'pending_count' => $pending_count,
                    'total_count' => count($payments),
                    'total_amount' => $total_amount,
                    'total_amount_formatted' => PagosuscriekpHelper::formatPrice($total_amount, $id_currency),
                    'paid_amount' => $paid_amount,
                    'paid_amount_formatted' => PagosuscriekpHelper::formatPrice($paid_amount, $id_currency),
                    'pending_amount' => $subscription->getPendingAmount(),
                    'pending_amount_formatted' => PagosuscriekpHelper::formatPrice($subscription->getPendingAmount(), $id_currency),
                    'percentage' => $percentage,
                    'is_fully_paid' => $subscription->isFullyPaid()
                );
            }
        }

        $this->context->smarty->assign(array(
            'subscriptions' => $subscriptions,
            'back_url' => $this->context->link->getPageLink('my-account', true)
        ));

        $this->setTemplate('module:pagosuscriekp/views/templates/front/account.tpl');
    }

    public function getBreadcrumbLinks()
    {
        $breadcrumb = parent::getBreadcrumbLinks();

        $breadcrumb['links'][] = array(
            'title' => $this->module->l('Mis suscripciones', 'account'),
            'url' => $this->context->link->getModuleLink($this->module->name, 'account')
        );

        return $breadcrumb;
    }

    public function setMedia()
    {
        parent::setMedia();

        // Agregar estilos CSS si es necesario
        $this->context->controller->addCSS($this->module->getPathUri() . 'views/css/front.css');
    }
}
