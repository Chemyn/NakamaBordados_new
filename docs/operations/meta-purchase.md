# Purchase de Meta en WooCommerce

WooCommerce programa un `Purchase` cuando un pedido con consentimiento de marketing entra en **Procesando**. El evento se envía desde WordPress y usa el número de pedido para evitar duplicados. Los pedidos anteriores requieren una nueva sesión de pago que guarde el consentimiento para que una transición posterior genere el evento.

## Configuración del servidor

WordPress reutiliza el token activo de PixelYourSite, Meta for WooCommerce o Meta pixel for WordPress cuando la conexión corresponde al píxel de Nakama. Para usar un token dedicado, configura `NAKAMA_META_CAPI_ACCESS_TOKEN` como variable del entorno de PHP o constante de `wp-config.php`. El identificador del píxel por defecto es el mismo del frontend. Para otro conjunto de datos, define también `NAKAMA_META_PIXEL_ID`.

Cuando falta el token o Meta rechaza definitivamente el envío, WooCommerce autoriza el respaldo del navegador al abrir la confirmación de un pedido pagado que entró en **Procesando** en las últimas 24 horas. Conserva el mismo identificador del evento y requiere el consentimiento del cliente.

Para validar en una copia, configura `NAKAMA_META_CAPI_TEST_EVENT_CODE` con el valor de **Probar eventos** en Meta. Fuera del dominio de producción, el módulo solo envía eventos si tiene ese código de pruebas.

## Verificación

1. Acepta las cookies de marketing y crea un pedido por transferencia que quede **En espera**. Abre y recarga la confirmación. Meta debe mostrar cero compras del pedido.
2. Cierra la confirmación y cambia el pedido a **Procesando** en WooCommerce. En **Probar eventos** debe aparecer un `Purchase` de servidor con el total, la moneda y los identificadores de catálogo del pedido.
3. Comprueba que volver a **Procesando** o recargar la confirmación no duplique el evento. El módulo toma el control de los eventos web de compra de los plugins oficiales para el mismo píxel y de PixelYourSite cuando Nakama es su único píxel de Meta. Revisa la pasarela y las conversiones configuradas por URL para identificar otras reglas de compra.

WooCommerce muestra los envíos programados en **Estado → Acciones programadas** bajo el grupo `nakama-meta`, y los errores definitivos en el registro `nakama-meta`.
