{* Formulario de un plan de cuotas *}

{function name=psc_row index=0 first=false inst=[]}
    <tr class="psc-row">
        <td class="text-center"><strong class="psc-number"></strong></td>
        <td>
            <div class="input-group">
                <input type="number" name="psc_inst[{$index}][percent]" class="form-control psc-percent" step="any" min="0" max="100" value="{$inst.percent|escape:'html':'UTF-8'}" required>
                <span class="input-group-addon">%</span>
            </div>
        </td>
        <td>
            {if $first}
                <p class="form-control-static">{l s='El día de la compra' mod='pagosuscriekp'}</p>
            {else}
                <select name="psc_inst[{$index}][type]" class="form-control psc-type">
                    <option value="days"{if $inst.date_type != 'fixed'} selected="selected"{/if}>{l s='Días después de la anterior' mod='pagosuscriekp'}</option>
                    <option value="fixed"{if $inst.date_type == 'fixed'} selected="selected"{/if}>{l s='Día fijo' mod='pagosuscriekp'}</option>
                </select>
            {/if}
        </td>
        <td>
            {if !$first}
                <div class="input-group psc-days">
                    <input type="number" name="psc_inst[{$index}][days]" class="form-control" min="1" value="{if $inst.date_type != 'fixed'}{$inst.days_after_purchase|intval}{else}30{/if}">
                    <span class="input-group-addon">{l s='días' mod='pagosuscriekp'}</span>
                </div>
                <div class="row psc-fixed">
                    <div class="col-xs-5">
                        <div class="input-group">
                            <span class="input-group-addon">{l s='Día' mod='pagosuscriekp'}</span>
                            <input type="number" name="psc_inst[{$index}][day]" class="form-control" min="1" max="31" value="{if $inst.fixed_date_day}{$inst.fixed_date_day|intval}{else}1{/if}">
                        </div>
                    </div>
                    <div class="col-xs-7">
                        <select name="psc_inst[{$index}][month]" class="form-control">
                            <option value="0">{l s='del mes siguiente que toque' mod='pagosuscriekp'}</option>
                            {foreach from=$psc_months key=number item=month}
                                <option value="{$number|intval}"{if $inst.fixed_date_month == $number} selected="selected"{/if}>{$month|escape:'html':'UTF-8'}</option>
                            {/foreach}
                        </select>
                    </div>
                </div>
            {/if}
        </td>
        <td class="text-center">
            {if !$first}
                <button type="button" class="btn btn-default btn-sm psc-remove" title="{l s='Quitar cuota' mod='pagosuscriekp'}"><i class="icon-trash"></i></button>
            {/if}
        </td>
    </tr>
{/function}

<form action="{$psc_action|escape:'html':'UTF-8'}" method="post" class="form-horizontal" id="psc-plan">
    <input type="hidden" name="submitPlan" value="1">
    {if $psc_id_plan}<input type="hidden" name="id_plan" value="{$psc_id_plan|intval}">{/if}

    <div class="panel">
        <div class="panel-heading">
            <i class="icon-list-alt"></i>
            {if $psc_id_plan}{l s='Editar plan de suscripción' mod='pagosuscriekp'}{else}{l s='Crear nuevo plan de suscripción' mod='pagosuscriekp'}{/if}
        </div>

        <div class="form-group">
            <label class="control-label col-lg-3 required">{l s='Nombre del plan' mod='pagosuscriekp'}</label>
            <div class="col-lg-9">
                <input type="text" name="plan_name" class="form-control" maxlength="255" value="{$psc_plan.name|escape:'html':'UTF-8'}" required>
                <p class="help-block">{l s='Es lo que ve el cliente al pagar. Por ejemplo: 3 cuotas sin intereses' mod='pagosuscriekp'}</p>
            </div>
        </div>

        <div class="form-group">
            <label class="control-label col-lg-3">{l s='Producto específico' mod='pagosuscriekp'}</label>
            <div class="col-lg-9">
                <select name="psc_id_product" id="psc-product" class="form-control">
                    <option value="0">{l s='Todos los productos' mod='pagosuscriekp'}</option>
                    {foreach from=$psc_products item=product}
                        <option value="{$product.id_product|intval}"{if $psc_plan.id_product == $product.id_product} selected="selected"{/if}>{$product.name|escape:'html':'UTF-8'}</option>
                    {/foreach}
                </select>
                <p class="help-block">{l s='Si eliges uno, el plan sale cuando ese producto está en el carrito. Las cuotas se calculan siempre sobre el total del pedido.' mod='pagosuscriekp'}</p>
            </div>
        </div>

        <div class="form-group" id="psc-combination-group" style="display:none">
            <label class="control-label col-lg-3">{l s='Combinación específica' mod='pagosuscriekp'}</label>
            <div class="col-lg-9">
                <select name="psc_id_product_attribute" id="psc-combination" class="form-control" data-selected="{$psc_plan.id_product_attribute|intval}">
                    <option value="0">{l s='Todas las combinaciones' mod='pagosuscriekp'}</option>
                </select>
            </div>
        </div>

        <div class="form-group">
            <label class="control-label col-lg-3">{l s='Activo' mod='pagosuscriekp'}</label>
            <div class="col-lg-9">
                <span class="switch prestashop-switch fixed-width-lg">
                    <input type="radio" name="active" id="active_on" value="1"{if $psc_plan.active} checked="checked"{/if}>
                    <label for="active_on">{l s='Sí' mod='pagosuscriekp'}</label>
                    <input type="radio" name="active" id="active_off" value="0"{if !$psc_plan.active} checked="checked"{/if}>
                    <label for="active_off">{l s='No' mod='pagosuscriekp'}</label>
                    <a class="slide-button btn"></a>
                </span>
            </div>
        </div>

        <div class="form-group">
            <label class="control-label col-lg-3 required">{l s='Cuotas' mod='pagosuscriekp'}</label>
            <div class="col-lg-9">
                <table class="table">
                    <thead>
                        <tr>
                            <th class="text-center">#</th>
                            <th>{l s='Parte del total' mod='pagosuscriekp'}</th>
                            <th>{l s='Vence' mod='pagosuscriekp'}</th>
                            <th></th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody id="psc-rows">
                        {foreach from=$psc_installments item=installment name=rows}
                            {call name=psc_row index=$smarty.foreach.rows.index first=$smarty.foreach.rows.first inst=$installment}
                        {/foreach}
                    </tbody>
                    <tfoot>
                        <tr>
                            <td></td>
                            <td><strong>{l s='Suma:' mod='pagosuscriekp'} <span id="psc-sum"></span> %</strong></td>
                            <td colspan="3">
                                <button type="button" class="btn btn-default btn-sm" id="psc-add"><i class="icon-plus"></i> {l s='Añadir cuota' mod='pagosuscriekp'}</button>
                                <button type="button" class="btn btn-default btn-sm" id="psc-split"><i class="icon-align-justify"></i> {l s='Repartir a partes iguales' mod='pagosuscriekp'}</button>
                            </td>
                        </tr>
                    </tfoot>
                </table>
                <p class="help-block">{l s='Deben sumar 100 %. Los céntimos del redondeo van a la última cuota.' mod='pagosuscriekp'}</p>
            </div>
        </div>

        <div class="panel-footer">
            <a href="{$psc_action|escape:'html':'UTF-8'}" class="btn btn-default"><i class="process-icon-cancel"></i> {l s='Cancelar' mod='pagosuscriekp'}</a>
            <button type="submit" class="btn btn-primary pull-right"><i class="icon-check"></i> {l s='Guardar plan' mod='pagosuscriekp'}</button>
        </div>
    </div>
</form>

<table style="display:none"><tbody id="psc-template">
    {call name=psc_row index='__N__' first=false inst=['percent' => '', 'date_type' => 'days', 'days_after_purchase' => 30, 'fixed_date_day' => 1, 'fixed_date_month' => 0]}
</tbody></table>

<script>
var pscAjaxUrl = {$psc_ajax_url nofilter};
{literal}
(function () {
    var rows = document.getElementById('psc-rows');
    var template = document.getElementById('psc-template').innerHTML;
    // Fuera del formulario y vaciada: sus campos obligatorios no deben validarse
    document.getElementById('psc-template').innerHTML = '';
    var next = rows.children.length;
    var product = document.getElementById('psc-product');
    var combination = document.getElementById('psc-combination');
    var group = document.getElementById('psc-combination-group');

    function refresh() {
        var sum = 0;
        Array.prototype.forEach.call(rows.children, function (row, i) {
            row.querySelector('.psc-number').textContent = i + 1;
            sum += parseFloat(row.querySelector('.psc-percent').value) || 0;
            var type = row.querySelector('.psc-type');
            if (type) {
                row.querySelector('.psc-days').style.display = type.value === 'fixed' ? 'none' : '';
                row.querySelector('.psc-fixed').style.display = type.value === 'fixed' ? '' : 'none';
            }
        });
        var label = document.getElementById('psc-sum');
        label.textContent = (Math.round(sum * 100) / 100).toString().replace('.', ',');
        label.style.color = Math.abs(sum - 100) > 0.1 ? '#c0392b' : '';
    }

    function closest(node, className) {
        while (node && node !== rows) {
            if (node.classList && node.classList.contains(className)) {
                return node;
            }
            node = node.parentNode;
        }
        return null;
    }

    document.getElementById('psc-add').addEventListener('click', function () {
        rows.insertAdjacentHTML('beforeend', template.replace(/__N__/g, next++));
        refresh();
    });
    document.getElementById('psc-split').addEventListener('click', function () {
        var part = Math.floor(10000 / rows.children.length) / 100;
        Array.prototype.forEach.call(rows.children, function (row, i) {
            var last = i === rows.children.length - 1;
            row.querySelector('.psc-percent').value = last ? Math.round((100 - part * i) * 100) / 100 : part;
        });
        refresh();
    });
    rows.addEventListener('click', function (event) {
        if (closest(event.target, 'psc-remove')) {
            rows.removeChild(closest(event.target, 'psc-row'));
            refresh();
        }
    });
    rows.addEventListener('input', refresh);
    rows.addEventListener('change', refresh);

    function loadCombinations() {
        combination.options.length = 1;
        group.style.display = 'none';
        if (!parseInt(product.value, 10)) {
            return;
        }
        var request = new XMLHttpRequest();
        request.open('GET', pscAjaxUrl + '&psc_product=' + encodeURIComponent(product.value));
        request.onload = function () {
            var list;
            try {
                list = JSON.parse(request.responseText);
            } catch (e) {
                list = [];
            }
            if (!list.length) {
                return;
            }
            list.forEach(function (item) {
                var selected = String(item.id_product_attribute) === combination.getAttribute('data-selected');
                combination.add(new Option(item.name, item.id_product_attribute, selected, selected));
            });
            group.style.display = '';
        };
        request.send();
    }

    if (window.jQuery && window.jQuery.fn.select2) {
        window.jQuery(product).select2({width: '100%'}).on('change', loadCombinations);
    } else {
        product.addEventListener('change', loadCombinations);
    }
    loadCombinations();
    refresh();
})();
{/literal}
</script>
