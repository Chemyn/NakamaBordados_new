# Purchase de Meta en WooCommerce

WooCommerce programa un `Purchase` cuando un pedido con consentimiento de marketing entra en **Procesando**. El evento se envía desde WordPress y usa el número de pedido para evitar duplicados. Los pedidos anteriores requieren una nueva sesión de pago que guarde el consentimiento para que una transición posterior genere el evento.

## Configuración del servidor

Configura `NAKAMA_META_CAPI_ACCESS_TOKEN` en `wp-config.php`, usando el token de la API de conversiones del conjunto de datos actual. El identificador del píxel por defecto es el mismo del frontend. Para otro conjunto de datos, define también `NAKAMA_META_PIXEL_ID`.

Para validar en una copia, configura `NAKAMA_META_CAPI_TEST_EVENT_CODE` con el valor de **Probar eventos** en Meta. Fuera del dominio de producción, el módulo solo envía eventos si tiene ese código de pruebas.

## Verificación

1. Acepta las cookies de marketing y crea un pedido por transferencia que quede **En espera**. Abre y recarga la confirmación. Meta debe mostrar cero compras del pedido.
2. Cierra la confirmación y cambia el pedido a **Procesando** en WooCommerce. En **Probar eventos** debe aparecer un `Purchase` de servidor con el total, la moneda y los identificadores de catálogo del pedido.
3. Comprueba que volver a **Procesando** o recargar la confirmación no duplique el evento. Revisa también la pasarela o el píxel de WordPress y las conversiones por URL para detectar una segunda regla de compra activa.

WooCommerce muestra los envíos programados en **Estado → Acciones programadas** bajo el grupo `nakama-meta`, y los errores definitivos en el registro `nakama-meta`.
