<?php
/**
 * Pago por suscripción: pago fraccionado en cuotas por transferencia.
 *
 * @author    josra
 * @copyright 2025-2026 josra
 * @license   Proprietary
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

require_once dirname(__FILE__) . '/classes/PagosuscriekpUpdater.php';
require_once dirname(__FILE__) . '/classes/PagosuscriekpHelper.php';
require_once dirname(__FILE__) . '/classes/Subscription.php';
require_once dirname(__FILE__) . '/classes/SubscriptionPayment.php';

class PagoSuscriekp extends PaymentModule
{
    /** Versión de la estructura de datos: al cambiarla, la tienda se pone al día sola aunque se suba por FTP */
    const SCHEMA = '1.1.0';

    private $html = '';

    public function __construct()
    {
        $this->name = 'pagosuscriekp';
        $this->tab = 'payments_gateways';
        $this->version = '1.1.0';
        $this->author = 'josra';
        $this->need_instance = 0;
        $this->ps_versions_compliancy = array('min' => '1.7.0.0', 'max' => _PS_VERSION_);
        $this->bootstrap = true;

        parent::__construct();

        $this->displayName = $this->l('Pago por Suscripción');
        $this->description = $this->l('Permite a los clientes pagar mediante suscripción/fraccionamiento de pagos');
        $this->confirmUninstall = $this->l('¿Desinstalar el módulo? Si hay suscripciones registradas, sus cuotas se conservan por si lo vuelves a instalar.');

        if ($this->active && Configuration::getGlobalValue('PAGOSUSCRIEKP_SCHEMA') !== self::SCHEMA) {
            $this->updateDatabase();
        }
    }

    public function getUpdater()
    {
        return new PagosuscriekpUpdater($this);
    }

    /** Aviso diario al servidor de actualizaciones (solo en el back-office) */
    public function hookActionAdminControllerSetMedia($params)
    {
        $this->getUpdater()->maybePing();
    }

    /** PS 8.1+: la versión nueva aparece en Gestor de módulos > Actualizaciones */
    public function hookActionListModules($params)
    {
        return $this->getUpdater()->getNativeModuleList();
    }

    /** Hooks propios del módulo en esta versión de PrestaShop */
    private function getModuleHooks()
    {
        return array(
            'paymentOptions',
            'paymentReturn',
            'displayCustomerAccount',
            'actionOrderStatusPostUpdate',
            'actionCronJob',
            version_compare(_PS_VERSION_, '1.7.7.0', '>=') ? 'displayAdminOrderMain' : 'displayAdminOrder',
        );
    }

    public function registerModuleHooks()
    {
        $ok = $this->getUpdater()->registerHooks();
        foreach ($this->getModuleHooks() as $hook) {
            if (!$this->isRegisteredInHook($hook)) {
                $ok = $this->registerHook($hook) && $ok;
            }
        }

        return $ok;
    }

    public function install()
    {
        return parent::install()
            && $this->installDb()
            && $this->updateDatabase()
            && $this->registerModuleHooks();
    }

    /**
     * Pone al día las tablas y borra los archivos de versiones anteriores que ya no se usan.
     * Se puede ejecutar las veces que haga falta.
     */
    public function updateDatabase()
    {
        $db = Db::getInstance();
        $payment = _DB_PREFIX_ . 'pagosuscriekp_payment';
        $installment = _DB_PREFIX_ . 'pagosuscriekp_plan_installment';

        $columns = array(
            array($payment, 'installment_number', 'int(11) NOT NULL DEFAULT 1 AFTER `id_subscription`'),
            array($payment, 'last_reminder_sent', 'datetime DEFAULT NULL AFTER `id_order_payment`'),
            array($installment, 'date_type', 'varchar(10) NOT NULL DEFAULT "days" AFTER `days_after_purchase`'),
            array($installment, 'fixed_date_day', 'int(11) DEFAULT NULL AFTER `date_type`'),
            array($installment, 'fixed_date_month', 'int(11) DEFAULT NULL AFTER `fixed_date_day`'),
            array($installment, 'percent', 'decimal(10,6) DEFAULT NULL AFTER `amount`'),
        );
        $ok = true;
        foreach ($columns as $column) {
            if (!$db->executeS('SHOW COLUMNS FROM `' . $column[0] . '` LIKE "' . $column[1] . '"')) {
                $ok = $db->execute('ALTER TABLE `' . $column[0] . '` ADD `' . $column[1] . '` ' . $column[2]) && $ok;
            }
        }

        // Los planes en euros pasan a porcentaje con el mismo reparto
        $ok = $ok && $db->execute(
            'UPDATE `' . $installment . '` i
            INNER JOIN (
                SELECT `id_plan`, SUM(`amount`) AS total, COUNT(*) AS n
                FROM `' . $installment . '` GROUP BY `id_plan`
            ) t ON t.`id_plan` = i.`id_plan`
            SET i.`percent` = IF(t.total > 0, i.`amount` / t.total * 100, 100 / t.n)
            WHERE i.`percent` IS NULL'
        );

        if (!Configuration::get('PAGOSUSCRIEKP_REMINDER_DAYS')) {
            Configuration::updateValue('PAGOSUSCRIEKP_REMINDER_DAYS', 3);
        }

        $this->removeOldFiles();
        $ok = $this->createOrderState() && $ok;

        // El estado "Pago completado" pedía un correo sin plantilla, que fallaba siempre
        $id_completed = (int) Configuration::get('PAGOSUSCRIEKP_COMPLETED_STATE');
        if ($id_completed) {
            $db->execute('UPDATE `' . _DB_PREFIX_ . 'order_state` SET `send_email` = 0 WHERE `id_order_state` = ' . $id_completed . ' AND `module_name` = "pagosuscriekp"');
        }

        if ($ok) {
            Configuration::updateGlobalValue('PAGOSUSCRIEKP_SCHEMA', self::SCHEMA);
        }

        return $ok;
    }

    /** La actualización no borra archivos: los de depuración enseñaban datos de la tienda */
    private function removeOldFiles()
    {
        $files = array(
            'debug.php',
            'debug.log',
            'test_email.php',
            'check_db.php',
            'logs/cron.log',
            'controllers/admin/AdminPagoSuscriekpController.php',
            'views/templates/admin/plan_form.tpl',
            'views/templates/admin/subscription_view.tpl',
        );
        foreach ($files as $file) {
            $path = dirname(__FILE__) . '/' . $file;
            if (is_file($path)) {
                @unlink($path);
            }
        }
    }

    public function uninstall()
    {
        $this->getUpdater()->notifyUninstall();

        // Con suscripciones registradas se conservan las tablas y los estados: son cobros pendientes
        $keep = (int) Db::getInstance()->getValue('SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'pagosuscriekp_subscription`') > 0;

        if (!parent::uninstall() || (!$keep && !$this->uninstallDb())) {
            return false;
        }

        $keys = array(
            'PAGOSUSCRIEKP_SCHEMA',
            'PAGOSUSCRIEKP_UPD_TS',
            'PAGOSUSCRIEKP_UPD_INFO',
            'PAGOSUSCRIEKP_UPD_SU',
            'PAGOSUSCRIEKP_UPD_LT',
        );
        if (!$keep) {
            $keys = array_merge($keys, array(
                'PAGOSUSCRIEKP_BANK_OWNER',
                'PAGOSUSCRIEKP_BANK_DETAILS',
                'PAGOSUSCRIEKP_BANK_ADDRESS',
                'PAGOSUSCRIEKP_REMINDER_DAYS',
                'PAGOSUSCRIEKP_ORDER_STATE',
                'PAGOSUSCRIEKP_COMPLETED_STATE',
            ));
        }
        foreach ($keys as $key) {
            Configuration::deleteByName($key);
        }

        return true;
    }

    private function installDb()
    {
        $sql = array();

        // Tabla de suscripciones
        $sql[] = 'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'pagosuscriekp_subscription` (
            `id_subscription` int(11) NOT NULL AUTO_INCREMENT,
            `id_order` int(11) NOT NULL,
            `id_customer` int(11) NOT NULL,
            `id_product` int(11) DEFAULT NULL,
            `id_product_attribute` int(11) DEFAULT NULL,
            `status` varchar(50) NOT NULL DEFAULT "active",
            `date_add` datetime NOT NULL,
            `date_upd` datetime NOT NULL,
            PRIMARY KEY (`id_subscription`),
            KEY `id_order` (`id_order`),
            KEY `id_customer` (`id_customer`)
        ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8;';

        // Tabla de pagos de suscripción
        $sql[] = 'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'pagosuscriekp_payment` (
            `id_payment` int(11) NOT NULL AUTO_INCREMENT,
            `id_subscription` int(11) NOT NULL,
            `installment_number` int(11) NOT NULL DEFAULT 1,
            `amount` decimal(20,6) NOT NULL,
            `due_date` date NOT NULL,
            `paid` tinyint(1) NOT NULL DEFAULT 0,
            `date_paid` datetime DEFAULT NULL,
            `id_order_payment` int(11) DEFAULT NULL,
            `last_reminder_sent` datetime DEFAULT NULL,
            `date_add` datetime NOT NULL,
            PRIMARY KEY (`id_payment`),
            KEY `id_subscription` (`id_subscription`)
        ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8;';

        // Tabla de planes de suscripción
        $sql[] = 'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'pagosuscriekp_plan` (
            `id_plan` int(11) NOT NULL AUTO_INCREMENT,
            `name` varchar(255) NOT NULL,
            `id_product` int(11) DEFAULT NULL,
            `id_product_attribute` int(11) DEFAULT NULL,
            `active` tinyint(1) NOT NULL DEFAULT 1,
            `date_add` datetime NOT NULL,
            `date_upd` datetime NOT NULL,
            PRIMARY KEY (`id_plan`)
        ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8;';

        // Tabla de cuotas del plan
        $sql[] = 'CREATE TABLE IF NOT EXISTS `' . _DB_PREFIX_ . 'pagosuscriekp_plan_installment` (
            `id_installment` int(11) NOT NULL AUTO_INCREMENT,
            `id_plan` int(11) NOT NULL,
            `installment_number` int(11) NOT NULL,
            `amount` decimal(20,6) NOT NULL DEFAULT 0,
            `percent` decimal(10,6) DEFAULT NULL,
            `days_after_purchase` int(11) NOT NULL,
            `date_type` varchar(10) NOT NULL DEFAULT "days",
            `fixed_date_day` int(11) DEFAULT NULL,
            `fixed_date_month` int(11) DEFAULT NULL,
            PRIMARY KEY (`id_installment`),
            KEY `id_plan` (`id_plan`)
        ) ENGINE=' . _MYSQL_ENGINE_ . ' DEFAULT CHARSET=utf8;';

        foreach ($sql as $query) {
            if (!Db::getInstance()->execute($query)) {
                return false;
            }
        }

        return true;
    }

    private function uninstallDb()
    {
        foreach (array('payment', 'subscription', 'plan_installment', 'plan') as $table) {
            if (!Db::getInstance()->execute('DROP TABLE IF EXISTS `' . _DB_PREFIX_ . 'pagosuscriekp_' . $table . '`')) {
                return false;
            }
        }

        return true;
    }

    private function createOrderState()
    {
        // Crear estado "Pago por suscripción"
        $id_order_state = (int)Configuration::get('PAGOSUSCRIEKP_ORDER_STATE');

        if (!$id_order_state || !Validate::isLoadedObject(new OrderState($id_order_state))) {
            $orderState = new OrderState();
            $orderState->name = array();
            $orderState->module_name = $this->name;
            $orderState->send_email = false;
            $orderState->color = '#34209E';
            $orderState->hidden = false;
            $orderState->delivery = false;
            $orderState->logable = false;
            $orderState->invoice = false; // NO generar factura hasta que se complete el pago
            $orderState->paid = false;

            $languages = Language::getLanguages(false);
            foreach ($languages as $language) {
                $orderState->name[$language['id_lang']] = 'Pago por suscripción';
            }

            if ($orderState->add()) {
                Configuration::updateValue('PAGOSUSCRIEKP_ORDER_STATE', (int)$orderState->id);
            } else {
                return false;
            }
        }

        // Crear estado "Pago completado"
        $id_completed_state = (int)Configuration::get('PAGOSUSCRIEKP_COMPLETED_STATE');

        if (!$id_completed_state || !Validate::isLoadedObject(new OrderState($id_completed_state))) {
            $completedState = new OrderState();
            $completedState->name = array();
            $completedState->module_name = $this->name;
            $completedState->send_email = false; // el módulo ya envía su propio correo
            $completedState->color = '#108510';
            $completedState->hidden = false;
            $completedState->delivery = false;
            $completedState->logable = true;
            $completedState->invoice = true;
            $completedState->paid = true;

            $languages = Language::getLanguages(false);
            foreach ($languages as $language) {
                $completedState->name[$language['id_lang']] = 'Pago completado';
            }

            if ($completedState->add()) {
                Configuration::updateValue('PAGOSUSCRIEKP_COMPLETED_STATE', (int)$completedState->id);
            } else {
                return false;
            }
        }

        return true;
    }

    /* ------------------------------------------------------------------ */
    /* Configuración                                                       */
    /* ------------------------------------------------------------------ */

    /**
     * URL completa de la configuración. En PrestaShop 9 un POST a index.php?controller=AdminModules
     * no llega al módulo, así que se usa la ruta nueva; en 1.7 y 8, la clásica (una relativa da 404).
     */
    public function getModuleUrl($extra = array())
    {
        if (version_compare(_PS_VERSION_, '9.0.0', '>=')) {
            return $this->context->link->getAdminLink('AdminModules', true, array_merge(array(
                'route' => 'admin_module_configure_action',
                'module_name' => $this->name,
            ), $extra));
        }

        return Tools::getShopDomainSsl(true) . __PS_BASE_URI__ . basename(_PS_ADMIN_DIR_) . '/index.php?'
            . http_build_query(array_merge(array(
                'controller' => 'AdminModules',
                'configure' => $this->name,
                'token' => Tools::getAdminTokenLite('AdminModules'),
            ), $extra), '', '&');
    }

    private function esc($value)
    {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }

    /** 33.333300 -> 33,33 */
    private static function formatPercent($percent)
    {
        return rtrim(rtrim(number_format((float) $percent, 2, ',', ''), '0'), ',');
    }

    /** Vuelve a la pantalla indicada; así recargar la página no repite la acción */
    private function redirectWith($message, $extra)
    {
        Tools::redirectAdmin($this->getModuleUrl(array_merge($extra, array('psc_msg' => $message))));
    }

    private function renderMessage()
    {
        $messages = array(
            'config' => array(1, $this->l('Configuración actualizada correctamente')),
            'plan' => array(1, $this->l('Plan guardado correctamente')),
            'plandel' => array(1, $this->l('Plan eliminado correctamente')),
            'paid' => array(1, $this->l('Pago marcado como pagado correctamente')),
            'allpaid' => array(1, $this->l('Todos los pagos han sido marcados como pagados')),
            'unpaid' => array(1, $this->l('Pago desmarcado correctamente. Si el pedido ya tenía factura o pago registrado en PrestaShop, revísalo en el propio pedido.')),
            'reminder' => array(1, $this->l('Recordatorio enviado correctamente')),
            'cancel' => array(1, $this->l('Suscripción cancelada correctamente')),
            'reactivate' => array(1, $this->l('Suscripción reactivada correctamente')),
            'notfound' => array(0, $this->l('No se ha hecho nada: esa suscripción o cuota ya no existe.')),
            'dberror' => array(0, $this->l('No se pudo guardar el cambio en la base de datos. Mira el registro de PrestaShop (Parámetros avanzados > Registros).')),
            'mailerror' => array(0, $this->l('No se pudo enviar el recordatorio: PrestaShop ha rechazado el correo. Revisa Parámetros avanzados > Correo electrónico.')),
            'alreadypaid' => array(0, $this->l('No se envía el recordatorio porque esa cuota ya está pagada.')),
        );
        $key = Tools::getValue('psc_msg');
        if (!is_string($key) || !isset($messages[$key])) {
            return '';
        }

        return $messages[$key][0] ? $this->displayConfirmation($messages[$key][1]) : $this->displayError($messages[$key][1]);
    }

    public function getContent()
    {
        if (Tools::getValue('psc_ajax') === 'combinations') {
            $this->ajaxGetCombinations();
        }

        $updater = $this->getUpdater();
        $output = $updater->processRequest();
        $this->registerModuleHooks();

        $this->html = '';
        $plan_form = false;
        if (Tools::isSubmit('submitPagoSuscriekpConfig')) {
            $this->postProcessConfig();
        } elseif (Tools::isSubmit('submitPlan')) {
            // Si vuelve es que hay un error: se enseña el formulario con lo escrito
            $this->postProcessPlan();
            $plan_form = true;
        } elseif (Tools::isSubmit('deleteplan')) {
            $this->postProcessDeletePlan();
        } else {
            $this->postProcessSubscription();
        }
        $output .= $this->renderMessage() . $this->html;

        if ($plan_form || Tools::isSubmit('addplan') || Tools::isSubmit('editplan')) {
            return $output . $this->renderPlanForm($plan_form);
        }
        if (Tools::isSubmit('viewsubscription')) {
            return $output . $this->renderSubscriptionView();
        }

        $active_tab = Tools::getValue('module_section', 'config');
        $content = $this->renderTabs($active_tab);
        if ($active_tab === 'planes') {
            $content .= $this->renderPlanesTab();
        } elseif ($active_tab === 'suscripciones') {
            $content .= $this->renderSuscripcionesTab();
        } else {
            $content .= $this->renderConfigTab();
        }

        $info = $updater->getInfo();
        $panel = $updater->renderPanel();

        return !empty($info['update_available']) ? $output . $panel . $content : $output . $content . $panel;
    }

    /**
     * Helper para generar enlace a pedido compatible con PS 1.7 y 8
     */
    private function getOrderAdminLink($id_order)
    {
        // PrestaShop 8+ usa orderId en lugar de id_order
        if (version_compare(_PS_VERSION_, '8.0.0', '>=')) {
            return $this->context->link->getAdminLink('AdminOrders', true, [], ['orderId' => (int)$id_order, 'vieworder' => 1]);
        } else {
            return $this->context->link->getAdminLink('AdminOrders') . '&id_order=' . (int)$id_order . '&vieworder';
        }
    }

    /**
     * Helper para generar enlace a cliente compatible con PS 1.7 y 8
     */
    private function getCustomerAdminLink($id_customer)
    {
        // PrestaShop 8+ usa customerId en lugar de id_customer
        if (version_compare(_PS_VERSION_, '8.0.0', '>=')) {
            return $this->context->link->getAdminLink('AdminCustomers', true, [], ['customerId' => (int)$id_customer, 'viewcustomer' => 1]);
        } else {
            return $this->context->link->getAdminLink('AdminCustomers') . '&id_customer=' . (int)$id_customer . '&viewcustomer';
        }
    }

    /**
     * Renderizar pestañas de navegación
     */
    private function renderTabs($active_tab)
    {
        $tabs = array(
            'config' => array($this->l('Configuración'), 'icon-cogs'),
            'planes' => array($this->l('Planes de Suscripción'), 'icon-list-alt'),
            'suscripciones' => array($this->l('Suscripciones'), 'icon-users'),
        );
        if (!is_string($active_tab) || !isset($tabs[$active_tab])) {
            $active_tab = 'config';
        }

        $html = '<div class="panel"><ul class="nav nav-tabs" role="tablist">';
        foreach ($tabs as $key => $tab) {
            $html .= '<li class="' . ($active_tab === $key ? 'active' : '') . '" role="presentation">
                        <a href="' . $this->esc($this->getModuleUrl(array('module_section' => $key))) . '">
                            <i class="' . $tab[1] . '"></i> ' . $tab[0] . '
                        </a>
                      </li>';
        }

        return $html . '</ul></div>';
    }

    /**
     * Procesar configuración
     */
    private function postProcessConfig()
    {
        $bank_owner = trim(Tools::getValue('PAGOSUSCRIEKP_BANK_OWNER'));
        $bank_details = trim(Tools::getValue('PAGOSUSCRIEKP_BANK_DETAILS'));
        $reminder_days = (int) Tools::getValue('PAGOSUSCRIEKP_REMINDER_DAYS');

        if ($bank_owner === '') {
            $this->html .= $this->displayError($this->l('El titular de la cuenta es obligatorio'));
        }
        if ($bank_details === '') {
            $this->html .= $this->displayError($this->l('Los datos bancarios son obligatorios'));
        }
        if ($reminder_days <= 0) {
            $this->html .= $this->displayError($this->l('Los días de aviso deben ser mayor que 0'));
        }
        if ($this->html !== '') {
            return;
        }

        Configuration::updateValue('PAGOSUSCRIEKP_BANK_OWNER', $bank_owner);
        Configuration::updateValue('PAGOSUSCRIEKP_BANK_DETAILS', $bank_details);
        Configuration::updateValue('PAGOSUSCRIEKP_BANK_ADDRESS', trim(Tools::getValue('PAGOSUSCRIEKP_BANK_ADDRESS')));
        Configuration::updateValue('PAGOSUSCRIEKP_REMINDER_DAYS', $reminder_days);

        $this->redirectWith('config', array('module_section' => 'config'));
    }

    /**
     * Cuotas enviadas en el formulario, ya normalizadas
     */
    private function getSubmittedInstallments()
    {
        $rows = Tools::getValue('psc_inst');
        $installments = array();
        foreach (is_array($rows) ? $rows : array() as $row) {
            $fixed = isset($row['type']) && $row['type'] === 'fixed';
            $first = !$installments;
            $month = $fixed && isset($row['month']) ? (int) $row['month'] : 0;
            $installments[] = array(
                'percent' => isset($row['percent']) ? (float) str_replace(',', '.', $row['percent']) : 0,
                'date_type' => $fixed && !$first ? 'fixed' : 'days',
                'days_after_purchase' => !$fixed && !$first && isset($row['days']) ? (int) $row['days'] : 0,
                'fixed_date_day' => $fixed && !$first && isset($row['day']) ? (int) $row['day'] : 0,
                'fixed_date_month' => !$first && $month >= 1 && $month <= 12 ? $month : 0,
            );
        }

        return $installments;
    }

    private function getPlanErrors($name, $installments)
    {
        $errors = array();
        if ($name === '') {
            $errors[] = $this->l('El nombre del plan es obligatorio');
        }
        if (!$installments) {
            $errors[] = $this->l('Debe añadir al menos una cuota');

            return $errors;
        }

        $sum = 0;
        foreach ($installments as $i => $installment) {
            $sum += $installment['percent'];
            if ($installment['percent'] <= 0) {
                $errors[] = sprintf($this->l('Cuota %d: el porcentaje debe ser mayor que 0'), $i + 1);
            }
            if ($i > 0 && $installment['date_type'] === 'days' && $installment['days_after_purchase'] < 1) {
                $errors[] = sprintf($this->l('Cuota %d: indica cuántos días pasan desde la anterior'), $i + 1);
            }
            if ($installment['date_type'] === 'fixed' && ($installment['fixed_date_day'] < 1 || $installment['fixed_date_day'] > 31)) {
                $errors[] = sprintf($this->l('Cuota %d: el día debe estar entre 1 y 31'), $i + 1);
            }
        }
        // Margen para repartos como 33,33 x 3: los céntimos que falten van a la última cuota
        if (abs($sum - 100) > 0.1) {
            $errors[] = sprintf($this->l('Las cuotas suman %s %% y deben sumar 100 %%'), self::formatPercent($sum));
        }

        return $errors;
    }

    /**
     * Procesar creación/edición de plan. Solo vuelve si hay errores.
     */
    private function postProcessPlan()
    {
        $id_plan = (int) Tools::getValue('id_plan');
        $name = trim(Tools::getValue('plan_name'));
        $id_product = (int) Tools::getValue('psc_id_product');
        $id_product_attribute = $id_product ? (int) Tools::getValue('psc_id_product_attribute') : 0;
        $installments = $this->getSubmittedInstallments();

        $errors = $this->getPlanErrors($name, $installments);
        if ($errors) {
            $this->html .= $this->displayError(implode('<br>', $errors));

            return;
        }

        $db = Db::getInstance();
        $values = '`name` = "' . pSQL($name) . '",
            `id_product` = ' . ($id_product ? $id_product : 'NULL') . ',
            `id_product_attribute` = ' . ($id_product_attribute ? $id_product_attribute : 'NULL') . ',
            `active` = ' . (int) (bool) Tools::getValue('active') . ',
            `date_upd` = NOW()';

        if ($id_plan) {
            $ok = $db->execute('UPDATE `' . _DB_PREFIX_ . 'pagosuscriekp_plan` SET ' . $values . ' WHERE `id_plan` = ' . $id_plan)
                && $db->execute('DELETE FROM `' . _DB_PREFIX_ . 'pagosuscriekp_plan_installment` WHERE `id_plan` = ' . $id_plan);
        } else {
            $ok = $db->execute('INSERT INTO `' . _DB_PREFIX_ . 'pagosuscriekp_plan` SET ' . $values . ', `date_add` = NOW()');
            $id_plan = (int) $db->Insert_ID();
        }

        foreach ($installments as $i => $installment) {
            $ok = $ok && $db->execute(
                'INSERT INTO `' . _DB_PREFIX_ . 'pagosuscriekp_plan_installment`
                (`id_plan`, `installment_number`, `amount`, `percent`, `days_after_purchase`, `date_type`, `fixed_date_day`, `fixed_date_month`)
                VALUES (' . $id_plan . ', ' . ($i + 1) . ', 0, ' . number_format($installment['percent'], 6, '.', '') . ', '
                . $installment['days_after_purchase'] . ', "' . pSQL($installment['date_type']) . '", '
                . ($installment['fixed_date_day'] ? $installment['fixed_date_day'] : 'NULL') . ', '
                . ($installment['fixed_date_month'] ? $installment['fixed_date_month'] : 'NULL') . ')'
            );
        }

        $this->redirectWith($ok ? 'plan' : 'dberror', array('module_section' => 'planes'));
    }

    /**
     * Procesar eliminación de plan. Las suscripciones ya creadas no cambian: tienen sus propias cuotas.
     */
    private function postProcessDeletePlan()
    {
        $id_plan = (int) Tools::getValue('id_plan');
        $ok = Db::getInstance()->execute('DELETE FROM `' . _DB_PREFIX_ . 'pagosuscriekp_plan_installment` WHERE id_plan = ' . $id_plan)
            && Db::getInstance()->execute('DELETE FROM `' . _DB_PREFIX_ . 'pagosuscriekp_plan` WHERE id_plan = ' . $id_plan);

        $this->redirectWith($ok ? 'plandel' : 'dberror', array('module_section' => 'planes'));
    }

    /**
     * Acciones sobre una suscripción o una de sus cuotas
     */
    private function postProcessSubscription()
    {
        $action = '';
        foreach (array('markPaid', 'markUnpaid', 'sendReminder', 'markAllPaid', 'cancelSubscription', 'reactivateSubscription') as $name) {
            if (Tools::isSubmit($name)) {
                $action = $name;
                break;
            }
        }
        if ($action === '') {
            return;
        }

        $subscription = new Subscription((int) Tools::getValue('id_subscription'));
        if (!Validate::isLoadedObject($subscription)) {
            $this->redirectWith('notfound', array('module_section' => 'suscripciones'));
        }
        $back = array(
            'module_section' => 'suscripciones',
            'viewsubscription' => 1,
            'id_subscription' => (int) $subscription->id,
        );

        if ($action === 'markAllPaid') {
            $this->redirectWith($subscription->markAsCompleted() ? 'allpaid' : 'dberror', $back);
        }
        if ($action === 'cancelSubscription') {
            $this->redirectWith($subscription->cancel() ? 'cancel' : 'dberror', $back);
        }
        if ($action === 'reactivateSubscription') {
            $this->redirectWith($subscription->reactivate() ? 'reactivate' : 'dberror', $back);
        }

        $payment = new SubscriptionPayment((int) Tools::getValue('id_payment'));
        if (!Validate::isLoadedObject($payment) || (int) $payment->id_subscription !== (int) $subscription->id) {
            $this->redirectWith('notfound', $back);
        }
        if ($action === 'markPaid') {
            $this->redirectWith($payment->markAsPaid() ? 'paid' : 'dberror', $back);
        }
        if ($action === 'markUnpaid') {
            $this->redirectWith($payment->markAsUnpaid() ? 'unpaid' : 'dberror', $back);
        }
        if ($payment->paid) {
            $this->redirectWith('alreadypaid', $back);
        }
        $this->redirectWith($payment->sendReminder() ? 'reminder' : 'mailerror', $back);
    }

    public function getCronToken()
    {
        return md5(_COOKIE_KEY_ . 'pagosuscriekp');
    }

    /**
     * Renderizar pestaña de configuración
     */
    private function renderConfigTab()
    {
        $has_active = (bool) Db::getInstance()->getValue('SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'pagosuscriekp_plan` WHERE `active` = 1');
        $warnings = '';
        if (!$has_active) {
            $warnings .= '<div class="alert alert-warning">
                <h4>' . $this->l('No hay planes de suscripción activos') . '</h4>
                <p>' . $this->l('Para que el método de pago aparezca en el checkout, necesitas crear al menos un plan de suscripción activo.') . '</p>
                <p><a href="' . $this->esc($this->getModuleUrl(array('module_section' => 'planes', 'addplan' => 1))) . '" class="btn btn-primary">
                    <i class="icon-plus"></i> ' . $this->l('Crear primer plan') . '
                </a></p>
            </div>';
        }

        $cron_url = $this->context->link->getModuleLink($this->name, 'cron', array('token' => $this->getCronToken()), true);
        $cron_info = '<div class="panel">
            <div class="panel-heading"><i class="icon-time"></i> ' . $this->l('Recordatorios automáticos') . '</div>
            <p>' . $this->l('Crea una tarea programada (en Plesk: Tareas programadas) que llame a esta dirección una vez al día. Cada cuota se avisa una sola vez, aunque la tarea se ejecute más veces.') . '</p>
            <p><strong>wget</strong></p>
            <pre>wget -q -O /dev/null "' . $this->esc($cron_url) . '"</pre>
            <p><strong>curl</strong></p>
            <pre>curl -s -o /dev/null "' . $this->esc($cron_url) . '"</pre>
        </div>';

        $fieldsForm = array(
            'form' => array(
                'legend' => array(
                    'title' => $this->l('Configuración General'),
                    'icon' => 'icon-cogs'
                ),
                'input' => array(
                    array(
                        'type' => 'text',
                        'label' => $this->l('Titular de la cuenta'),
                        'name' => 'PAGOSUSCRIEKP_BANK_OWNER',
                        'required' => true,
                        'desc' => $this->l('Nombre del titular de la cuenta bancaria')
                    ),
                    array(
                        'type' => 'textarea',
                        'label' => $this->l('Datos bancarios'),
                        'name' => 'PAGOSUSCRIEKP_BANK_DETAILS',
                        'required' => true,
                        'desc' => $this->l('IBAN, BIC/SWIFT y otros datos necesarios'),
                        'rows' => 5
                    ),
                    array(
                        'type' => 'textarea',
                        'label' => $this->l('Dirección del banco'),
                        'name' => 'PAGOSUSCRIEKP_BANK_ADDRESS',
                        'rows' => 3
                    ),
                    array(
                        'type' => 'text',
                        'label' => $this->l('Días de aviso antes del vencimiento'),
                        'name' => 'PAGOSUSCRIEKP_REMINDER_DAYS',
                        'required' => true,
                        'class' => 'fixed-width-sm',
                        'desc' => $this->l('Número de días antes del vencimiento para enviar el recordatorio')
                    ),
                ),
                'submit' => array(
                    'title' => $this->l('Guardar configuración'),
                    'class' => 'btn btn-default pull-right'
                )
            ),
        );

        $helper = new HelperForm();
        $helper->show_toolbar = false;
        $helper->table = $this->table;
        $helper->module = $this;
        $helper->default_form_language = (int) Configuration::get('PS_LANG_DEFAULT');
        $helper->allow_employee_form_lang = (int) Configuration::get('PS_BO_ALLOW_EMPLOYEE_FORM_LANG');
        $helper->identifier = $this->identifier;
        $helper->submit_action = 'submitPagoSuscriekpConfig';
        // La URL ya lleva su token
        $helper->currentIndex = $this->getModuleUrl(array('module_section' => 'config'));
        $helper->token = '';

        $values = array();
        foreach (array('BANK_OWNER', 'BANK_DETAILS', 'BANK_ADDRESS', 'REMINDER_DAYS') as $key) {
            $key = 'PAGOSUSCRIEKP_' . $key;
            $values[$key] = Tools::getValue($key, Configuration::get($key));
        }
        $helper->tpl_vars = array(
            'fields_value' => $values,
            'languages' => $this->context->controller->getLanguages(),
            'id_language' => $this->context->language->id,
        );

        return $warnings . $helper->generateForm(array($fieldsForm)) . $cron_info;
    }

    /**
     * Renderizar pestaña de planes
     */
    private function renderPlanesTab()
    {
        $plans = $this->getPlans();
        $base_url = htmlspecialchars($this->getModuleUrl(), ENT_QUOTES, 'UTF-8');

        $html = '<div class="panel">
            <div class="panel-heading">
                <i class="icon-list-alt"></i> ' . $this->l('Planes de Suscripción') . '
                <span class="badge">' . count($plans) . '</span>
                <span class="panel-heading-action">
                    <a class="btn btn-primary" href="' . $base_url . '&module_section=planes&addplan=1">
                        <i class="icon-plus"></i> ' . $this->l('Añadir plan') . '
                    </a>
                </span>
            </div>
            <div class="table-responsive">
                <table class="table">
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>' . $this->l('Nombre') . '</th>
                            <th>' . $this->l('Producto') . '</th>
                            <th>' . $this->l('Cuotas') . '</th>
                            <th>' . $this->l('Reparto') . '</th>
                            <th>' . $this->l('Estado') . '</th>
                            <th>' . $this->l('Acciones') . '</th>
                        </tr>
                    </thead>
                    <tbody>';

        if (count($plans) > 0) {
            foreach ($plans as $plan) {
                $product_name = $this->l('Todos los productos');
                if ($plan['id_product']) {
                    $product = new Product($plan['id_product'], false, $this->context->language->id);
                    $product_name = $product->name;

                    if ($plan['id_product_attribute']) {
                        $combination = new Combination($plan['id_product_attribute']);
                        $attributes = $combination->getAttributesName($this->context->language->id);
                        $attr_names = array();
                        foreach ($attributes as $attr) {
                            $attr_names[] = $attr['name'];
                        }
                        $product_name .= ' - ' . implode(', ', $attr_names);
                    }
                }

                $installments = $this->getPlanInstallments($plan['id_plan']);

                $split = array();
                foreach ($installments as $inst) {
                    $split[] = self::formatPercent($inst['percent']) . ' %';
                }

                $html .= '<tr>
                    <td>' . $plan['id_plan'] . '</td>
                    <td><strong>' . $this->esc($plan['name']) . '</strong></td>
                    <td>' . $this->esc($product_name) . '</td>
                    <td>' . count($installments) . ' ' . $this->l('cuotas') . '</td>
                    <td>' . implode(' + ', $split) . '</td>
                    <td>' . ($plan['active'] ? '<span class="badge badge-success">' . $this->l('Activo') . '</span>' : '<span class="badge badge-danger">' . $this->l('Inactivo') . '</span>') . '</td>
                    <td>
                        <a class="btn btn-default btn-sm" href="' . $base_url . '&module_section=planes&editplan=1&id_plan=' . $plan['id_plan'] . '">
                            <i class="icon-edit"></i> ' . $this->l('Editar') . '
                        </a>
                        <a class="btn btn-danger btn-sm" href="' . $base_url . '&module_section=planes&deleteplan=1&id_plan=' . $plan['id_plan'] . '" onclick="return confirm(\'' . $this->l('¿Eliminar este plan?') . '\')">
                            <i class="icon-trash"></i>
                        </a>
                    </td>
                </tr>';
            }
        } else {
            $html .= '<tr><td colspan="7" class="text-center">' . $this->l('No hay planes configurados') . '</td></tr>';
        }

        $html .= '</tbody>
                </table>
            </div>
        </div>';

        return $html;
    }

    /**
     * Renderizar pestaña de suscripciones
     */
    private function renderSuscripcionesTab()
    {
        $subscriptions = Subscription::getAll();
        $base_url = htmlspecialchars($this->getModuleUrl(), ENT_QUOTES, 'UTF-8');

        $html = '<div class="panel">
            <div class="panel-heading">
                <i class="icon-users"></i> ' . $this->l('Suscripciones') . '
                <span class="badge">' . count($subscriptions) . '</span>
            </div>
            <div class="table-responsive">
                <table class="table table-striped">
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>' . $this->l('Cliente') . '</th>
                            <th>' . $this->l('Pedido') . '</th>
                            <th>' . $this->l('Producto') . '</th>
                            <th>' . $this->l('Fecha') . '</th>
                            <th>' . $this->l('Estado') . '</th>
                            <th>' . $this->l('Progreso') . '</th>
                            <th>' . $this->l('Acciones') . '</th>
                        </tr>
                    </thead>
                    <tbody>';

        if (count($subscriptions) > 0) {
            foreach ($subscriptions as $sub) {
                $subscription = new Subscription($sub['id_subscription']);
                $customer = new Customer($subscription->id_customer);
                $payments = $subscription->getPayments();

                $paid_count = 0;
                foreach ($payments as $payment) {
                    if ($payment['paid']) {
                        $paid_count++;
                    }
                }

                $percentage = count($payments) > 0 ? round(($paid_count / count($payments)) * 100) : 0;

                $product_name = $this->l('Genérico');
                if ($subscription->id_product) {
                    $product = new Product($subscription->id_product, false, $this->context->language->id);
                    $product_name = $product->name;
                }

                $status_badge = $subscription->status == 'active'
                    ? '<span class="badge badge-success">' . $this->l('Activa') . '</span>'
                    : '<span class="badge badge-warning">' . $this->l('Cancelada') . '</span>';

                $html .= '<tr>
                    <td>' . $subscription->id . '</td>
                    <td>' . $this->esc($customer->firstname . ' ' . $customer->lastname) . '</td>
                    <td><a href="' . $this->getOrderAdminLink($subscription->id_order) . '" target="_blank">#' . $subscription->id_order . '</a></td>
                    <td>' . $this->esc($product_name) . '</td>
                    <td>' . PagosuscriekpHelper::formatDate($subscription->date_add, false) . '</td>
                    <td>' . $status_badge . '</td>
                    <td>
                        <span class="badge">' . $paid_count . '/' . count($payments) . '</span>
                        <div class="progress" style="margin-bottom:0; width: 100px; display: inline-block;">
                            <div class="progress-bar progress-bar-success" style="width: ' . $percentage . '%">' . $percentage . '%</div>
                        </div>
                    </td>
                    <td>
                        <a class="btn btn-default btn-sm" href="' . $base_url . '&module_section=suscripciones&viewsubscription=1&id_subscription=' . $subscription->id . '">
                            <i class="icon-eye"></i> ' . $this->l('Ver') . '
                        </a>
                    </td>
                </tr>';
            }
        } else {
            $html .= '<tr><td colspan="8" class="text-center">' . $this->l('No hay suscripciones registradas') . '</td></tr>';
        }

        $html .= '</tbody>
                </table>
            </div>
        </div>';

        return $html;
    }

    /**
     * Renderizar formulario de creación/edición de plan
     *
     * @param bool $submitted true para enseñar lo que se acaba de enviar (con errores)
     */
    private function renderPlanForm($submitted = false)
    {
        $id_plan = (int) Tools::getValue('id_plan');
        $plan = $id_plan ? Db::getInstance()->getRow('SELECT * FROM `' . _DB_PREFIX_ . 'pagosuscriekp_plan` WHERE id_plan = ' . $id_plan) : false;
        if ($id_plan && !$plan) {
            return $this->displayError($this->l('Ese plan ya no existe.')) . $this->renderPlanesTab();
        }

        $installments = $id_plan ? $this->getPlanInstallments($id_plan) : array();
        if (!$plan) {
            $plan = array('name' => '', 'id_product' => 0, 'id_product_attribute' => 0, 'active' => 1);
        }
        if ($submitted) {
            $plan = array(
                'name' => Tools::getValue('plan_name'),
                'id_product' => (int) Tools::getValue('psc_id_product'),
                'id_product_attribute' => (int) Tools::getValue('psc_id_product_attribute'),
                'active' => (int) Tools::getValue('active'),
            );
            $installments = $this->getSubmittedInstallments();
        }
        if (!$installments) {
            $installments = array(array('percent' => 100, 'date_type' => 'days', 'days_after_purchase' => 0, 'fixed_date_day' => 0, 'fixed_date_month' => 0));
        }
        foreach ($installments as &$installment) {
            $installment['percent'] = (float) $installment['percent'];
        }
        unset($installment);

        $this->context->smarty->assign(array(
            'psc_id_plan' => $id_plan,
            'psc_plan' => $plan,
            'psc_installments' => array_values($installments),
            'psc_products' => Product::getProducts($this->context->language->id, 0, 0, 'name', 'ASC'),
            'psc_months' => array(
                1 => $this->l('Enero'), 2 => $this->l('Febrero'), 3 => $this->l('Marzo'), 4 => $this->l('Abril'),
                5 => $this->l('Mayo'), 6 => $this->l('Junio'), 7 => $this->l('Julio'), 8 => $this->l('Agosto'),
                9 => $this->l('Septiembre'), 10 => $this->l('Octubre'), 11 => $this->l('Noviembre'), 12 => $this->l('Diciembre'),
            ),
            'psc_action' => $this->getModuleUrl(array('module_section' => 'planes')),
            'psc_ajax_url' => json_encode($this->getModuleUrl(array('psc_ajax' => 'combinations'))),
        ));

        return $this->context->smarty->fetch(_PS_MODULE_DIR_ . $this->name . '/views/templates/admin/plan.tpl');
    }

    /**
     * Renderizar vista de detalles de suscripción
     */
    private function renderSubscriptionView()
    {
        // Intentar obtener el ID de suscripción de ambos parámetros posibles
        $id_subscription = (int)Tools::getValue('id_subscription');
        if (!$id_subscription) {
            $id_subscription = (int)Tools::getValue('viewsubscription');
        }
        $subscription = new Subscription($id_subscription);
        $base_url = htmlspecialchars($this->getModuleUrl(), ENT_QUOTES, 'UTF-8');

        if (!Validate::isLoadedObject($subscription)) {
            return $this->displayError($this->l('Suscripción no encontrada'));
        }

        $customer = new Customer($subscription->id_customer);
        $order = new Order($subscription->id_order);
        $payments = $subscription->getPayments();

        $total_amount = $subscription->getTotalAmount();
        $paid_amount = $subscription->getPaidAmount();
        $pending_amount = $subscription->getPendingAmount();
        $is_fully_paid = $subscription->isFullyPaid();

        $percentage = $total_amount > 0 ? round(($paid_amount / $total_amount) * 100) : 0;

        $html = '<div class="panel">
            <div class="panel-heading">
                <i class="icon-user"></i> ' . $this->l('Detalles de la suscripción') . ' #' . $subscription->id . '
                ' . ($subscription->status == 'active'
                    ? '<span class="badge badge-success">' . $this->l('Activa') . '</span>'
                    : '<span class="badge badge-warning">' . $this->l('Cancelada') . '</span>') . '
            </div>
            <div class="panel-body">

                <div class="row">
                    <div class="col-md-6">
                        <h4>' . $this->l('Información del cliente') . '</h4>
                        <dl class="well list-detail">
                            <dt>' . $this->l('Cliente:') . '</dt>
                            <dd><a href="' . $this->getCustomerAdminLink($customer->id) . '" target="_blank">' . $this->esc($customer->firstname . ' ' . $customer->lastname) . '</a></dd>

                            <dt>' . $this->l('Email:') . '</dt>
                            <dd>' . $this->esc($customer->email) . '</dd>

                            <dt>' . $this->l('Pedido:') . '</dt>
                            <dd><a href="' . $this->getOrderAdminLink($order->id) . '" target="_blank">' . $this->esc($order->reference) . '</a></dd>

                            <dt>' . $this->l('Fecha de creación:') . '</dt>
                            <dd>' . PagosuscriekpHelper::formatDate($subscription->date_add, true) . '</dd>
                        </dl>
                    </div>

                    <div class="col-md-6">
                        <h4>' . $this->l('Resumen financiero') . '</h4>
                        <dl class="well list-detail">
                            <dt>' . $this->l('Total suscripción:') . '</dt>
                            <dd><strong style="font-size: 18px;">' . PagosuscriekpHelper::formatPrice($total_amount, $order->id_currency) . '</strong></dd>

                            <dt>' . $this->l('Total pagado:') . '</dt>
                            <dd><strong style="color: #27ae60; font-size: 16px;">' . PagosuscriekpHelper::formatPrice($paid_amount, $order->id_currency) . '</strong></dd>

                            <dt>' . $this->l('Pendiente:') . '</dt>
                            <dd><strong style="color: #e74c3c; font-size: 16px;">' . PagosuscriekpHelper::formatPrice($pending_amount, $order->id_currency) . '</strong></dd>

                            <dt>' . $this->l('Progreso:') . '</dt>
                            <dd>
                                <div class="progress">
                                    <div class="progress-bar progress-bar-success" style="width: ' . $percentage . '%">' . $percentage . '%</div>
                                </div>
                            </dd>
                        </dl>
                    </div>
                </div>

                <hr>

                <div class="row">
                    <div class="col-md-12">
                        <h4>' . $this->l('Acciones') . '</h4>
                        <div class="btn-group">';

        if ($subscription->status == 'active' && !$is_fully_paid) {
            $html .= '<a href="' . $base_url . '&module_section=suscripciones&viewsubscription=1&id_subscription=' . $subscription->id . '&markAllPaid=1"
                           class="btn btn-success"
                           onclick="return confirm(\'' . $this->l('¿Marcar todos los pagos como pagados?') . '\');">
                            <i class="icon-check"></i> ' . $this->l('Marcar todo como pagado') . '
                        </a>';
        }

        if ($subscription->status == 'active') {
            $html .= '<a href="' . $base_url . '&module_section=suscripciones&cancelSubscription=1&id_subscription=' . $subscription->id . '"
                           class="btn btn-warning"
                           onclick="return confirm(\'' . $this->l('¿Cancelar esta suscripción?') . '\');">
                            <i class="icon-times"></i> ' . $this->l('Cancelar suscripción') . '
                        </a>';
        } else {
            $html .= '<a href="' . $base_url . '&module_section=suscripciones&reactivateSubscription=1&id_subscription=' . $subscription->id . '"
                           class="btn btn-success"
                           onclick="return confirm(\'' . $this->l('¿Reactivar esta suscripción?') . '\');">
                            <i class="icon-check"></i> ' . $this->l('Reactivar suscripción') . '
                        </a>';
        }

        $html .= '        </div>
                    </div>
                </div>

                <hr>

                <h4>' . $this->l('Pagos programados') . '</h4>';

        if (count($payments) > 0) {
            $html .= '<div class="table-responsive">
                    <table class="table table-bordered table-hover">
                        <thead>
                            <tr>
                                <th style="width: 60px;" class="text-center">#</th>
                                <th>' . $this->l('Importe') . '</th>
                                <th>' . $this->l('Fecha vencimiento') . '</th>
                                <th class="text-center">' . $this->l('Estado') . '</th>
                                <th>' . $this->l('Fecha de pago') . '</th>
                                <th>' . $this->l('Último recordatorio') . '</th>
                                <th class="text-center" style="width: 200px;">' . $this->l('Acciones') . '</th>
                            </tr>
                        </thead>
                        <tbody>';

            $num = 1;
            $today = date('Y-m-d');
            foreach ($payments as $payment) {
                $is_overdue = ($payment['due_date'] < $today && !$payment['paid']);
                $row_class = $payment['paid'] ? 'success' : ($is_overdue ? 'danger' : 'warning');

                $html .= '<tr class="' . $row_class . '">
                    <td class="text-center"><strong>' . $num . '</strong></td>
                    <td><strong style="font-size: 16px;">' . PagosuscriekpHelper::formatPrice($payment['amount'], $order->id_currency) . '</strong></td>
                    <td>' . PagosuscriekpHelper::formatDate($payment['due_date'], false);

                if ($is_overdue) {
                    $html .= '<br><span class="badge badge-danger"><i class="icon-warning"></i> ' . $this->l('Vencido') . '</span>';
                }

                $html .= '</td>
                    <td class="text-center">';

                if ($payment['paid']) {
                    $html .= '<span class="badge badge-success"><i class="icon-check"></i> ' . $this->l('Pagado') . '</span>';
                } else {
                    $html .= '<span class="badge badge-warning"><i class="icon-time"></i> ' . $this->l('Pendiente') . '</span>';
                }

                $html .= '</td>
                    <td>' . ($payment['date_paid'] ? PagosuscriekpHelper::formatDate($payment['date_paid'], true) : '<span class="text-muted">-</span>') . '</td>
                    <td>' . ($payment['last_reminder_sent'] ? PagosuscriekpHelper::formatDate($payment['last_reminder_sent'], true) : '<span class="text-muted">-</span>') . '</td>
                    <td class="text-center">';

                if (!$payment['paid']) {
                    $html .= '<a href="' . $base_url . '&module_section=suscripciones&viewsubscription=1&id_subscription=' . $subscription->id . '&markPaid=1&id_payment=' . $payment['id_payment'] . '"
                               class="btn btn-success btn-xs"
                               onclick="return confirm(\'' . $this->l('¿Marcar este pago como pagado?') . '\');">
                                <i class="icon-check"></i> ' . $this->l('Marcar pagado') . '
                            </a> ';
                    $html .= '<a href="' . $base_url . '&module_section=suscripciones&viewsubscription=1&id_subscription=' . $subscription->id . '&sendReminder=1&id_payment=' . $payment['id_payment'] . '"
                               class="btn btn-info btn-xs"
                               onclick="return confirm(\'' . $this->l('¿Enviar recordatorio al cliente?') . '\');">
                                <i class="icon-envelope"></i> ' . $this->l('Enviar recordatorio') . '
                            </a>';
                } else {
                    $html .= '<a href="' . $base_url . '&module_section=suscripciones&viewsubscription=1&id_subscription=' . $subscription->id . '&markUnpaid=1&id_payment=' . $payment['id_payment'] . '"
                               class="btn btn-warning btn-xs"
                               onclick="return confirm(\'' . $this->l('¿Desmarcar este pago?') . '\');">
                                <i class="icon-undo"></i> ' . $this->l('Desmarcar') . '
                            </a>';
                }

                $html .= '</td>
                </tr>';
                $num++;
            }

            $html .= '</tbody>
                    </table>
                </div>';
        } else {
            $html .= '<div class="alert alert-warning"><i class="icon-warning"></i> ' . $this->l('No hay pagos registrados para esta suscripción.') . '</div>';
        }

        $html .= '    </div>
            <div class="panel-footer">
                <a href="' . $base_url . '&module_section=suscripciones" class="btn btn-default">
                    <i class="icon-arrow-left"></i> ' . $this->l('Volver al listado') . '
                </a>
            </div>
        </div>

        <style>
        .list-detail dt {
            font-weight: 600;
            color: #555;
            margin-bottom: 5px;
        }
        .list-detail dd {
            margin-bottom: 15px;
        }
        .table tbody tr.success {
            background-color: #dff0d8;
        }
        .table tbody tr.warning {
            background-color: #fcf8e3;
        }
        .table tbody tr.danger {
            background-color: #f2dede;
        }
        .progress {
            height: 30px;
            margin-bottom: 0;
        }
        .progress-bar {
            line-height: 30px;
            font-weight: bold;
        }
        </style>';

        return $html;
    }

    private function getPlans()
    {
        $rows = Db::getInstance()->executeS('SELECT * FROM `' . _DB_PREFIX_ . 'pagosuscriekp_plan` ORDER BY id_plan DESC');

        return is_array($rows) ? $rows : array();
    }

    public function getPlanInstallments($id_plan)
    {
        $rows = Db::getInstance()->executeS(
            'SELECT * FROM `' . _DB_PREFIX_ . 'pagosuscriekp_plan_installment`
            WHERE id_plan = ' . (int) $id_plan . '
            ORDER BY installment_number ASC'
        );

        return is_array($rows) ? $rows : array();
    }

    /* ------------------------------------------------------------------ */
    /* Tienda                                                              */
    /* ------------------------------------------------------------------ */

    public function hookPaymentOptions($params)
    {
        if (!$this->active) {
            return array();
        }

        $cart = $params['cart'];
        $total = (float) $cart->getOrderTotal(true, Cart::BOTH);
        $options = array();

        foreach ($this->getAvailablePlansForCart($cart) as $plan) {
            $schedule = PagosuscriekpHelper::buildSchedule($this->getPlanInstallments($plan['id_plan']), $total, date('Y-m-d'));
            if (!$schedule) {
                continue;
            }

            $option = new PrestaShop\PrestaShop\Core\Payment\PaymentOption();
            $option->setModuleName($this->name)
                ->setCallToActionText($this->l('Pago por suscripción') . ' - ' . $plan['name'])
                ->setAction($this->context->link->getModuleLink($this->name, 'validation', array('id_plan' => (int) $plan['id_plan']), true))
                ->setAdditionalInformation($this->renderPaymentInfo($plan, $schedule, $total, (int) $cart->id_currency));
            $options[] = $option;
        }

        return $options;
    }

    /** Planes que se pueden aplicar a este carrito */
    public function getAvailablePlansForCart($cart)
    {
        $products = $cart->getProducts();
        $plans = array();

        // Primero buscar planes genéricos (sin producto específico)
        $sql = 'SELECT * FROM `' . _DB_PREFIX_ . 'pagosuscriekp_plan` 
                WHERE active = 1 AND id_product IS NULL';
        $generic_plans = Db::getInstance()->executeS($sql);
        
        if ($generic_plans) {
            $plans = array_merge($plans, $generic_plans);
        }

        // Luego buscar planes específicos para los productos del carrito
        foreach ($products as $product) {
            $sql = 'SELECT * FROM `' . _DB_PREFIX_ . 'pagosuscriekp_plan` 
                    WHERE active = 1 
                    AND id_product = ' . (int)$product['id_product'];
            
            if (isset($product['id_product_attribute']) && $product['id_product_attribute']) {
                $sql .= ' AND (id_product_attribute = ' . (int)$product['id_product_attribute'] . ' OR id_product_attribute IS NULL)';
            } else {
                $sql .= ' AND id_product_attribute IS NULL';
            }

            $product_plans = Db::getInstance()->executeS($sql);
            if ($product_plans) {
                $plans = array_merge($plans, $product_plans);
            }
        }

        // Eliminar duplicados
        $unique_plans = array();
        foreach ($plans as $plan) {
            $unique_plans[$plan['id_plan']] = $plan;
        }

        return array_values($unique_plans);
    }

    /** Cuotas con importes y fechas listos para las plantillas */
    private function presentPayments($payments, $id_currency)
    {
        foreach ($payments as &$payment) {
            $payment['amount_formatted'] = PagosuscriekpHelper::formatPrice($payment['amount'], $id_currency);
            $payment['due_date_formatted'] = PagosuscriekpHelper::formatDate($payment['due_date']);
            $payment['date_paid_formatted'] = isset($payment['date_paid']) ? PagosuscriekpHelper::formatDate($payment['date_paid'], true) : '-';
        }
        unset($payment);

        return $payments;
    }

    private function getBankTplVars()
    {
        return array(
            'bank_owner' => Configuration::get('PAGOSUSCRIEKP_BANK_OWNER'),
            'bank_details' => nl2br($this->esc(Configuration::get('PAGOSUSCRIEKP_BANK_DETAILS'))),
            'bank_address' => nl2br($this->esc(Configuration::get('PAGOSUSCRIEKP_BANK_ADDRESS'))),
        );
    }

    private function renderPaymentInfo($plan, $schedule, $total, $id_currency)
    {
        $this->context->smarty->assign(array_merge($this->getBankTplVars(), array(
            'plan' => $plan,
            'installments' => $this->presentPayments($schedule, $id_currency),
            'total_formatted' => PagosuscriekpHelper::formatPrice($total, $id_currency),
        )));

        return $this->context->smarty->fetch('module:pagosuscriekp/views/templates/hook/payment_infos.tpl');
    }

    public function hookPaymentReturn($params)
    {
        if (!$this->active || empty($params['order'])) {
            return '';
        }

        $order = $params['order'];
        $subscription = Subscription::getByOrderId($order->id);
        if (!$subscription) {
            return '';
        }

        $this->context->smarty->assign(array_merge($this->getBankTplVars(), array(
            'subscription' => $subscription,
            'payments' => $this->presentPayments($subscription->getPayments(), (int) $order->id_currency),
            'total_formatted' => PagosuscriekpHelper::formatPrice($subscription->getTotalAmount(), (int) $order->id_currency),
            'shop_name' => $this->context->shop->name,
        )));

        return $this->fetch('module:pagosuscriekp/views/templates/hook/payment_return.tpl');
    }

    public function hookDisplayCustomerAccount($params)
    {
        return $this->context->smarty->fetch('module:pagosuscriekp/views/templates/front/my-account-link.tpl');
    }

    /* ------------------------------------------------------------------ */
    /* Pedidos y recordatorios                                             */
    /* ------------------------------------------------------------------ */

    /** Ficha del pedido hasta 1.7.6. Desde 1.7.7 se usa displayAdminOrderMain y aquí no se pinta nada, para no salir dos veces */
    public function hookDisplayAdminOrder($params)
    {
        return version_compare(_PS_VERSION_, '1.7.7.0', '>=') ? '' : $this->renderAdminOrder((int) $params['id_order']);
    }

    public function hookDisplayAdminOrderMain($params)
    {
        return $this->renderAdminOrder((int) $params['id_order']);
    }

    private function renderAdminOrder($id_order)
    {
        $subscription = Subscription::getByOrderId($id_order);
        if (!$subscription) {
            return '';
        }

        $id_currency = $subscription->getIdCurrency();
        $this->context->smarty->assign(array(
            'subscription' => $subscription,
            'payments' => $this->presentPayments($subscription->getPayments(), $id_currency),
            'total_formatted' => PagosuscriekpHelper::formatPrice($subscription->getTotalAmount(), $id_currency),
            'paid_formatted' => PagosuscriekpHelper::formatPrice($subscription->getPaidAmount(), $id_currency),
            'pending_formatted' => PagosuscriekpHelper::formatPrice($subscription->getPendingAmount(), $id_currency),
            'module_link' => $this->getModuleUrl(array(
                'module_section' => 'suscripciones',
                'viewsubscription' => 1,
                'id_subscription' => (int) $subscription->id,
            )),
        ));

        return $this->display(__FILE__, 'views/templates/hook/admin_order.tpl');
    }

    /** Pedido cancelado o reembolsado: la suscripción se cancela y dejan de salir recordatorios */
    public function hookActionOrderStatusPostUpdate($params)
    {
        if (empty($params['newOrderStatus']) || empty($params['id_order'])) {
            return;
        }
        $closed = array((int) Configuration::get('PS_OS_CANCELED'), (int) Configuration::get('PS_OS_REFUND'));
        if (!in_array((int) $params['newOrderStatus']->id, $closed, true)) {
            return;
        }

        $subscription = Subscription::getByOrderId((int) $params['id_order']);
        if ($subscription && $subscription->status === 'active' && !$subscription->isFullyPaid()) {
            $subscription->cancel();
        }
    }

    /** Módulo "cronjobs" de PrestaShop, si está instalado */
    public function hookActionCronJob($params = array())
    {
        SubscriptionPayment::sendDueReminders();
    }

    /**
     * Obtener combinaciones de un producto via AJAX
     */
    private function ajaxGetCombinations()
    {
        $id_product = (int) Tools::getValue('psc_product');
        
        if (!$id_product) {
            die(json_encode(array('error' => 'Invalid product ID')));
        }

        $product = new Product($id_product);
        
        if (!Validate::isLoadedObject($product)) {
            die(json_encode(array('error' => 'Product not found')));
        }

        $combinations = $product->getAttributeCombinations($this->context->language->id);
        
        if (!$combinations) {
            die(json_encode(array()));
        }

        // Agrupar por id_product_attribute
        $grouped = array();
        foreach ($combinations as $combination) {
            $id_attr = $combination['id_product_attribute'];
            if (!isset($grouped[$id_attr])) {
                $grouped[$id_attr] = array(
                    'id_product_attribute' => $id_attr,
                    'name' => array()
                );
            }
            $grouped[$id_attr]['name'][] = $combination['attribute_name'];
        }

        // Formatear resultado
        $result = array();
        foreach ($grouped as $id_attr => $data) {
            $result[] = array(
                'id_product_attribute' => $id_attr,
                'name' => implode(', ', $data['name'])
            );
        }

        die(json_encode($result));
    }
}
