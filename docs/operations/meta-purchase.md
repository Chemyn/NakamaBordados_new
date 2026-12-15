# Purchase y Lead de Meta en WooCommerce

WordPress programa un `Purchase` cuando la página de agradecimiento valida la clave de un pedido y el visitante ha aceptado las cookies de marketing. También se registra una transferencia pendiente que ya tiene método de pago. Los pedidos fallidos, cancelados, reembolsados y borradores quedan fuera. El número de pedido identifica el evento para evitar duplicados en recargas y reintentos.

Una solicitud guardada desde el cotizador web con consentimiento de marketing programa un `Lead` con su folio NK. El evento se envía sin importe ni productos. El registro original de la solicitud queda excluido de `Purchase`. Cuando se cobra una cotización mediante checkout, el nuevo pedido de pago sigue la misma regla de compra que los demás pedidos.

## Configuración del servidor

WordPress reutiliza el token activo de PixelYourSite, Meta for WooCommerce o Meta pixel for WordPress cuando la conexión corresponde al píxel de Nakama. Para usar un token dedicado, configura `NAKAMA_META_CAPI_ACCESS_TOKEN` como variable del entorno de PHP o constante de `wp-config.php`. El identificador del píxel por defecto es el mismo del frontend. Para otro conjunto de datos, define también `NAKAMA_META_PIXEL_ID`.

Cuando falta el token o Meta rechaza definitivamente el envío, WooCommerce puede autorizar el respaldo del navegador en una confirmación elegible durante las primeras 24 horas. El respaldo conserva el identificador del evento y requiere el consentimiento del cliente.

Para validar en una copia, configura `NAKAMA_META_CAPI_TEST_EVENT_CODE` con el valor de **Probar eventos** en Meta. Fuera del dominio de producción, el módulo solo envía eventos si tiene ese código de pruebas.

## Verificación

En la ficha de cada pedido o cotización, el bloque **Meta CAPI** muestra el estado del envío. **Aceptado por la API de Meta** se muestra cuando la API confirmó que recibió el evento, con la fecha y hora de WordPress. El bloque indica si el pedido tiene identificadores de clic y navegador guardados. La atribución publicitaria se consulta en el Administrador de anuncios.

Cuando el cliente acepta el aviso de cookies actualizado, `Purchase` añade correo, teléfono, nombre, apellidos, ciudad, estado, país y código postal de facturación que estén disponibles y se puedan normalizar. `Lead` añade el correo, el teléfono, el nombre y los apellidos que el cliente escribió en el cotizador. Un teléfono de 10 dígitos sin lada se toma como número del país de la tienda. Se prepara cada hash SHA-256 al construir la solicitud a Meta.

El aviso de cookies v2 cubre pedidos y solicitudes de cotización, y vuelve a mostrarse a quien solo aceptó el anterior. Con el consentimiento v1, `Purchase` conserva los datos de facturación y `Lead` se envía sin datos de contacto. Para comprobar la cobertura, abre los eventos **Comprar** y **Cliente potencial** en el Administrador de eventos y consulta **Calidad de coincidencias de eventos**.

1. Acepta las cookies de marketing, termina un checkout por transferencia y abre la página de agradecimiento mientras el pago sigue pendiente. Meta debe recibir un `Purchase` de servidor con el total, la moneda y los identificadores de catálogo del pedido.
2. Recarga la confirmación y pasa el pedido a **Procesando**. Comprueba que se mantenga un solo `Purchase` para el pedido. Cambiar el estado de un pedido por sí solo tampoco debe programar un evento nuevo.
3. Comprueba que rechazar las cookies de marketing y abrir enlaces de confirmación inválidos mantenga la compra sin enviar. El módulo toma el control de los eventos web de compra de los plugins oficiales para el mismo píxel y de PixelYourSite cuando Nakama es su único píxel de Meta.
4. Envía una solicitud nueva desde el cotizador con cookies de marketing aceptadas. En **Probar eventos** debe aparecer un solo `Lead` de servidor con el ID `nakama-lead-NK-…`, con correo y teléfono entre sus parámetros de cliente. El `Lead` del navegador usa el mismo ID y Meta lo deduplica. Si se paga después, confirma que el `Purchase` corresponda al pedido creado en checkout.

WooCommerce muestra los envíos programados en **Estado → Acciones programadas** bajo el grupo `nakama-meta`, y los errores definitivos en el registro `nakama-meta`.
