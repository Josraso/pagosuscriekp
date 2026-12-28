# Cambios

## 1.1.1 — 2026-12-28

- Se conservan los colores de la tienda: recuadro bancario negro, tabla de cuotas con texto negro y fondo gris en la cuenta del cliente. El texto del recuadro negro va siempre en blanco para que se lea en cualquier tema.

## 1.1.0 — 2026-12-28

**Cuotas**
- Las cuotas se definen en porcentaje y siempre suman el total del pedido, con envío e impuestos. Los planes que ya tenías en euros se convierten solos con el mismo reparto.
- El plan elegido se comprueba con el carrito antes de crear el pedido.
- Una cuota el día 29, 30 o 31 vence el último día en los meses más cortos.
- Una cuota con día fijo puede ser cada mes o en un mes concreto.

**Recordatorios**
- Cada cuota se avisa una sola vez, aunque la tarea programada se ejecute varias veces. Si un día falla, se avisa al siguiente.
- Nueva dirección para la tarea programada, con token, en la configuración del módulo. La antigua sigue funcionando en PrestaShop 1.7 y 8.
- Si el cliente usa un idioma sin plantilla, recibe el correo en español.

**Pedidos**
- Al pagar la última cuota, un pedido que ya está en preparación, enviado o entregado conserva su estado.
- Al cancelar o reembolsar un pedido se cancela su suscripción y dejan de salir recordatorios.
- Si se desmarca una cuota de un pedido completado, el pedido vuelve a "Pago por suscripción".
- Recargar la página después de marcar un pago ya no repite el correo al cliente.

**Compatibilidad y seguridad**
- Compatible con PrestaShop 9: precios, pestañas y formularios de la configuración.
- Corregida la página de confirmación del pedido, que fallaba al mostrar los importes.
- "Mis suscripciones" muestra la fecha en que se pagó cada cuota.
- Se eliminan los archivos de depuración, que se podían abrir desde fuera.
- Al desinstalar se conservan las suscripciones registradas.

**Actualizaciones**
- El módulo avisa cuando hay una versión nueva y se actualiza desde su configuración.

## 1.0.0 — 2025-10-30

- Primera versión: planes de cuotas, pago por transferencia, correos y "Mis suscripciones".
