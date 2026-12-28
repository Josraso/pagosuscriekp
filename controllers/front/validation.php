<?php
/**
 * Crea el pedido, la suscripción y sus cuotas
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class PagoSuscriekpValidationModuleFrontController extends ModuleFrontController
{
    public function postProcess()
    {
        // Verificar que el módulo está activo
        if (!$this->module->active) {
            Tools::redirect('index.php?controller=order&step=1');
        }

        // Obtener el carrito
        $cart = $this->context->cart;

        // Validaciones del carrito
        if ($cart->id_customer == 0 
            || $cart->id_address_delivery == 0 
            || $cart->id_address_invoice == 0 
            || !$this->module->active
        ) {
            Tools::redirect('index.php?controller=order&step=1');
        }

        // Verificar que el cliente está autorizado
        $authorized = false;
        foreach (Module::getPaymentModules() as $module) {
            if ($module['name'] == 'pagosuscriekp') {
                $authorized = true;
                break;
            }
        }

        if (!$authorized) {
            die($this->module->l('Este método de pago no está disponible.', 'validation'));
        }

        // Obtener el cliente
        $customer = new Customer($cart->id_customer);

        if (!Validate::isLoadedObject($customer)) {
            Tools::redirect('index.php?controller=order&step=1');
        }

        // Recarga o doble clic: el pedido de este carrito ya existe
        if ($cart->orderExists()) {
            $id_order = (int) Db::getInstance()->getValue(
                'SELECT `id_order` FROM `' . _DB_PREFIX_ . 'orders` WHERE `id_cart` = ' . (int) $cart->id . ' ORDER BY `id_order` DESC'
            );
            $this->redirectToConfirmation($cart, $id_order, $customer);
        }

        // El plan tiene que ser uno de los que se ofrecen para este carrito
        $id_plan = (int) Tools::getValue('id_plan');
        $plan = null;
        foreach ($this->module->getAvailablePlansForCart($cart) as $available) {
            if ((int) $available['id_plan'] === $id_plan) {
                $plan = $available;
            }
        }
        if (!$plan) {
            $this->errors[] = $this->module->l('El plan seleccionado no está disponible para este carrito', 'validation');
            $this->redirectWithNotifications('index.php?controller=order&step=1');
        }

        // Las cuotas se calculan antes de crear el pedido: si algo no cuadra, no queda un pedido a medias
        $total = (float) $cart->getOrderTotal(true, Cart::BOTH);
        $schedule = PagosuscriekpHelper::buildSchedule($this->module->getPlanInstallments($id_plan), $total, date('Y-m-d'));
        if (!$schedule) {
            $this->errors[] = $this->module->l('Este plan no se puede aplicar al importe del carrito', 'validation');
            $this->redirectWithNotifications('index.php?controller=order&step=1');
        }

        $this->module->validateOrder(
            (int) $cart->id,
            (int) Configuration::get('PAGOSUSCRIEKP_ORDER_STATE'),
            $total,
            'Pago por suscripción - ' . $plan['name'],
            null,
            array(),
            (int) $cart->id_currency,
            false,
            $customer->secure_key
        );

        $id_order = (int) $this->module->currentOrder;
        if (!$id_order) {
            $this->errors[] = $this->module->l('PrestaShop no ha podido crear el pedido. No se ha registrado ninguna cuota; vuelve a intentarlo.', 'validation');
            $this->redirectWithNotifications('index.php?controller=order&step=1');
        }

        // Con el pedido ya creado, un fallo aquí se registra pero no manda al cliente a repetir la compra
        try {
            $this->createSubscription($id_order, $plan, $schedule, $customer);
        } catch (Exception $e) {
            PrestaShopLogger::addLog('pagosuscriekp: el pedido ' . $id_order . ' se ha creado sin su suscripción completa: ' . $e->getMessage(), 3, null, 'Order', $id_order, true);
        }

        $this->redirectToConfirmation($cart, $id_order, $customer);
    }

    private function redirectToConfirmation($cart, $id_order, $customer)
    {
        Tools::redirect('index.php?controller=order-confirmation&id_cart=' . (int) $cart->id
            . '&id_module=' . (int) $this->module->id
            . '&id_order=' . (int) $id_order
            . '&key=' . $customer->secure_key);
    }

    private function createSubscription($id_order, $plan, $schedule, $customer)
    {
        $subscription = new Subscription();
        $subscription->id_order = $id_order;
        $subscription->id_customer = (int) $customer->id;
        $subscription->id_product = $plan['id_product'] ? (int) $plan['id_product'] : null;
        $subscription->id_product_attribute = $plan['id_product_attribute'] ? (int) $plan['id_product_attribute'] : null;
        $subscription->status = 'active';

        if (!$subscription->add() || !$subscription->createPayments($schedule)) {
            throw new Exception('no se pudieron guardar las cuotas en la base de datos');
        }

        $this->sendConfirmationEmail($subscription, $customer, new Order($id_order));
    }

    private function sendConfirmationEmail($subscription, $customer, $order)
    {
        $text = '';
        $html = '';
        $cell = '<td style="padding: 12px; border-bottom: 1px solid #dddddd;">';
        foreach ($subscription->getPayments() as $payment) {
            $amount = PagosuscriekpHelper::formatPrice($payment['amount'], $order->id_currency);
            $date = PagosuscriekpHelper::formatDate($payment['due_date']);
            $text .= '- ' . $amount . ' - Vencimiento: ' . $date . "\n";
            $html .= '<tr>' . $cell . 'Pago ' . (int) $payment['installment_number'] . '</td>'
                . $cell . '<strong>' . $amount . '</strong></td>'
                . $cell . $date . '</td></tr>';
        }

        PagosuscriekpHelper::sendMail(
            'subscription_confirmation',
            $this->module->l('Confirmación de tu suscripción', 'validation'),
            array_merge(PagosuscriekpHelper::bankVars(), array(
                '{email}' => $customer->email,
                '{order_total}' => PagosuscriekpHelper::formatPrice($subscription->getTotalAmount(), $order->id_currency),
                '{payments_list}' => $text,
                '{payments_list_html}' => $html,
            )),
            $customer,
            $order
        );
    }
}
