=== Khipu for WooCommerce ===
Contributors: Khipu
Tags: payment gateway, Khipu, chile, peru, argentina
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 4.3.4
License: GPLv2 or later
License URI: http://www.gnu.org/licenses/gpl-2.0.html

Permite el uso de khipu en WooCommerce, khipu es un medio de pago que permite pagar usando Cuentas Bancarias en Chile, Perú y Argentina.

== Description ==

Permite el uso de khipu en WooCommerce, khipu es un medio de pago que permite pagar usando Cuentas Bancarias en Chile, Perú y Argentina.

**Aviso legal:** Este plugin no está afiliado ni respaldado por Automattic Inc. o por la marca WooCommerce. “WooCommerce” es una marca registrada de Automattic Inc.


== Installation ==

1. Descargar el archivo woocommerce-khipu-gateway.zip, el cual contiene el plugin WooCommerce Khipu para WordPress.
2. Abrir en el navegador el administrador de tu tienda WooCommerce e ingresar con tu usuario y clave de administrador.
3. En el menú ir a “Plugins”, luego clic en “Añadir nuevo” y seleccionar “Añadir plugins”.
4. Examina y sube el archivo que descargaste en el paso 1, luego clic en “Volver a la página de plugins” y activarlo.
5. Buscamos el plugin instalado llamado “Khipu” en Woocommerce->Ajustes->Pagos y presionamos el botón “Configuración”.
6. Ahora accede a tu cuenta de Khipu aquí, luego haz clic en “Opciones de la cuenta”, dirígete a la última sección “Para integrar Khipu a tu sitio web” y busca ahí tu Id de cobrador y la llave.
7. Copia el Id de cobrador, vuelve a la página de administración de WooCommerce y pégalo en el campo “Id cobrador”.
8. Repite el paso 7, pero esta vez copiando y pegando la “Llave secreta” y luego presiona “Guardar cambios”.
9. En la misma sección, crea un nuevo API KEY y repite el paso anterior, copiando y pegando en el formulario de configuración del plugin.
10. Guarda los cambios: el plugin trae los medios de pago de tu cuenta a la tabla «Medios de pago», una fila por medio. En cada fila eliges si está activo, el nombre que ve el comprador en el checkout (por defecto «Khipu - {medio}», hasta 60 caracteres), su descripción y, con el interruptor «Embebido», si se paga dentro de tu tienda (izquierda, por defecto) o en el sitio de Khipu (derecha). El modo Embebido aplica a la transferencia simplificada y al pago por QR (LigoPay en Perú, NAVE en Argentina); la transferencia manual siempre va por redirección. En soles, LigoPay se ofrece hasta 500 soles y la transferencia manual solo sobre 500 soles. Si Khipu habilita un medio nuevo en tu cuenta, aparece en la tabla como «Nuevo, sin habilitar» y no se muestra en el checkout hasta que lo actives y guardes. Si un medio deja de estar en tu cuenta, su fila se conserva y no se ofrece hasta que Khipu lo vuelva a habilitar. Al actualizar desde una versión anterior, la tabla se arma sola con la configuración que tenías, así que el checkout queda igual. Los medios de pago de Khipu se ordenan solos: transferencia simplificada primero y transferencia manual al final.

== Frequently asked questions ==

No hay preguntas aún.

== Screenshots ==

1. https://s3.amazonaws.com/static.khipu.com/woocommerce/activate-plugin.png
2. https://s3.amazonaws.com/static.khipu.com/woocommerce/khipu-settings.png
3. https://s3.amazonaws.com/static.khipu.com/id-cobrador.png

== Changelog ==
4.3.4 El panel de Khipu ahora tiene la tabla «Medios de pago», con una fila por cada medio de tu cuenta: en cada fila eliges si está activo, el nombre que ve el comprador en el checkout (hasta 60 caracteres), su descripción y si se paga Embebido o por Redirección. La tabla reemplaza a «Título», «Descripción», «Modo de pago» y «Medios de pago a mostrar». Al actualizar se arma sola con tu configuración actual, así que el checkout queda igual, salvo que «Transferencia normal» ahora se llama «Transferencia manual». Un medio que Khipu habilita después aparece en la tabla como «Nuevo, sin habilitar» y se ofrece cuando lo actives. Si cambias el Id de cobrador, la tabla se arma de nuevo con los medios de la cuenta nueva y el panel te avisa. Al guardar el panel se consultan los medios de pago de tu cuenta. Íconos nuevos en el checkout, según la moneda de la tienda (Chile, Perú y Argentina), más grandes y a la derecha del nombre del medio de pago. Si el comprador cierra el pago embebido sin pagar, ve «El pago no se completó» con un enlace para volver al carrito. Si cancela en el sitio de Khipu, vuelve al carrito, que conserva sus productos, con un aviso. Con transferencia manual vuelve a la página del pedido, que sigue esperando el pago. Si la página de pago de un pedido se abre dos veces al mismo tiempo, las dos usan el mismo cobro. Mensajes más claros cuando Khipu no puede crear el pago. El aviso de API key rechazada también aparece cuando la API key quedó mal escrita. Mejoras en los avisos de la API key y de las notificaciones de pago. El asunto del cobro se ajusta al largo que acepta Khipu.
4.3.3 Si la API de Khipu rechaza la API key configurada, Khipu deja de aparecer en el checkout y de consultar la API, y el admin muestra un aviso (y se envía un correo al destinatario de «Nuevo pedido») con los pasos para actualizarla. Al guardar una API key que la API acepta, Khipu vuelve a aparecer solo; tu ajuste «Habilitado» no cambia. La API key se vuelve a verificar antes de marcarla como rechazada. Una API key rechazada se vuelve a probar sola (la primera vez a los 5 minutos y después cada hora), y Khipu vuelve a aparecer cuando la API la acepta. Los errores pasajeros de Khipu (no responde o responde con error) no deshabilitan Khipu: se siguen usando los últimos medios de pago consultados y la consulta se reintenta cada vez más espaciada (hasta 15 minutos). Aviso en el admin cuando varias notificaciones de pago seguidas no coinciden con la Llave configurada. Las notificaciones de pago devuelven el código HTTP correcto también con PHP-FPM y PHP 8.5.
4.3.2 El modo Embebido ahora también aplica al pago por QR (LigoPay en Perú, NAVE en Argentina): se paga dentro de la tienda, igual que la transferencia simplificada. La transferencia normal siempre va por redirección. Cada cobro de transferencia simplificada o de QR se crea con el medio que eligió el comprador, así que Khipu muestra solo ese medio. En soles, LigoPay se ofrece hasta 500 soles (el límite que Ligo aplica a sus QR) y la transferencia normal solo sobre 500 soles, igual que el corte que hace Khipu entre esos dos medios. Un medio que Khipu habilita en tu cuenta después de configurar el plugin ya no aparece solo en el checkout: se marca como «Nuevo» en el panel y se ofrece cuando lo actives. Al actualizar, los medios que tu tienda ya ofrecía se siguen ofreciendo. Al actualizar: si tu tienda tiene guardado el modo Embebido (es el valor por defecto), el pago por QR pasa a abrirse dentro de la tienda, también si tu cuenta no tiene transferencia simplificada; si está en Redirección, sigue en Redirección. Correcciones: un error de Khipu al consultar un cobro guardado ya no se muestra como «pago en verificación»; un pedido con un cobro que no existe o es de otra cuenta de cobro se puede volver a pagar y cancelar; si Khipu avisa dos veces del cierre del pago, el pedido se cancela una sola vez. Seguridad: la página de pago de un pedido de un cliente registrado solo la ve y la cancela ese cliente con su sesión, como en la página «Pagar pedido» de WooCommerce (los pedidos de invitado siguen con la llave del pedido); un aviso de pago de un cobro distinto del último creado para el pedido se consulta a Khipu y solo marca el pedido como pagado si ese cobro es de tu cuenta, está pagado y corresponde a ese pedido, monto y moneda (queda una nota en el pedido); en ese caso el último cobro, si sigue pendiente, se elimina en Khipu para que no se pague dos veces. Un pago que Khipu confirma cuando el pedido ya está cancelado no lo reactiva: el pedido sigue cancelado, sin registrar el pago, sin tocar el stock ni enviar correos al comprador; queda una nota y se envía un correo al administrador de la tienda (al destinatario de «Nuevo pedido») para que decidas si entregas lo pagado con un pedido nuevo o devuelves el dinero. Si un pedido ya pagado recibe el pago de otro cobro, queda una nota para que revises si el comprador pagó dos veces. Cuando un pedido de Khipu se cancela (por vencimiento de la retención de stock o a mano), su cobro se elimina en Khipu si sigue pendiente (en segundo plano, unos segundos después); si ya está pagado o no se puede consultar, no se toca y queda una nota. La configuración de versiones anteriores a 4.3.0 que guardaba credenciales (por pasarela, y la de versiones 3.x y anteriores a 3.0) se elimina sola cuando el panel de Khipu ya tiene tus credenciales. Si después vuelves a una versión anterior a 4.3.0, tendrás que configurar Khipu de nuevo.
4.3.1 Soporte para Argentina (ARS): pago por QR (NAVE) como medio propio, siempre por redirección. Los medios de pago de Khipu se ordenan solos (transferencia simplificada primero, transferencia normal al final). Aviso en el panel si la tienda está en ARS con 0 decimales. Si ya guardaste la selección de medios, marca «Pago por QR» en el panel para ofrecerlo. Correcciones: un aviso de pago repetido ya no revive pedidos cancelados o reembolsados; dos avisos simultáneos no completan el pago dos veces; la llave y la API key se muestran como contraseña y no viajan por la REST; la opción «Khipu» de Ajustes → Pagos queda activa aunque tu cuenta no tenga transferencia normal. Requiere WooCommerce 8.5 o superior.
4.3.0 Un solo panel de configuración de Khipu con título y descripción editables, pago embebido (modo Embebido o Redirección) y selección de los medios de pago de la cuenta. Soporte para Perú (PEN): transferencia normal y LigoPay, con pago por redirección (el modo embebido es solo para transferencia simplificada). Importante: al actualizar hay que volver a ingresar el Id de cobrador, la llave y la API Key. Ya no se pueden usar dos cuentas de cobro distintas en la misma tienda, el modo por defecto pasa a Embebido (solo para transferencia simplificada, si está activa) y aparecen todos los medios de pago que tenga la cuenta.
4.2.0 Devolución de dinero (reembolso total o parcial) de pedidos pagados con Khipu, desde la lista de pedidos
4.1.5 Cumplimiento normas Wordpress
4.1 Compatibilidad con Woocomerce Blocks
4.0.2 Log de Versión
4.0 Actualización a API 3.0 Khipu
3.6 Compatible con PHP8
3.5 Incluye detalle de compra en el comprobante de pago
3.4 Habilitado para operar en Chile, Argentina y España
3.2 Compatible con Wordpress 6.0
3.1 Permite elegir estado luego del apgo recibido.
3.0 Uso del timeout de woocommerce para recuperación de stock al crear un pago, detección automática de medios de pago disponibles.
2.9 Cambio de nombre en configuración de woocommerce
2.8.1 Corrección de URL de cancelación para permitir al usuario volver al carro
2.8 Agrega URL de cancelación para permitir al usuario volver al carro
2.7 Mejoras de UX
2.6 Se agrega soporte para Webpay
2.5 Se agrega soporte para PayMe
1.6 Mejoras para compatibilidad con php 5.2
1.5 Uso de API de notificación 1.3
1.4 Chequeo de existencia del plugin WooCommerce
1.3 Uso de API khipu 1.3
1.0 Versión inicial


== Upgrade Notice ==

= 4.3.4 =
El panel de Khipu ahora tiene una tabla «Medios de pago»: por cada medio eliges si está activo, su nombre, su descripción y si es Embebido o Redirección. Se arma sola con tu configuración actual; no tienes que hacer nada. Revísala en WooCommerce → Ajustes → Pagos → Khipu.

= 4.3.3 =
Si ves el aviso «Khipu está deshabilitado en tu checkout», revisa la API key (o crea una nueva) en tu cuenta de Khipu, pégala en WooCommerce → Ajustes → Pagos → Khipu y guarda los cambios.

= 4.3.2 =
Si tu tienda está en modo Embebido (el valor por defecto), el pago por QR (LigoPay, NAVE) pasa a abrirse dentro de tu tienda. Para que el comprador pague en el sitio de Khipu, cambia «Modo de pago» a Redirección en WooCommerce → Ajustes → Pagos → Khipu.

= 4.3.1 =
Pago por QR para Argentina. Si ya habías guardado «Medios de pago a mostrar», entra al panel de Khipu y marca «Pago por QR» para ofrecerlo; si nunca lo guardaste, aparece solo cuando tu cuenta lo tiene.

= 4.3.0 =
Un solo panel de Khipu: tras actualizar, vuelve a ingresar Id de cobrador, llave y API Key en WooCommerce → Ajustes → Pagos → Khipu. Una sola cuenta de cobro por tienda. Embebido es el modo por defecto (solo transferencia simplificada) y aparecen todos los medios de tu cuenta.

== External services ==

Este plugin se conecta al servicio externo “Khipu Payment API” para crear y consultar pagos.

- Servicios: API de Khipu (https://payment-api.khipu.com) y, en modo Embebido, el script del navegador https://js.khipu.com/v1/kws.js. Proveedor: https://khipu.com

- ¿Qué datos se envían y cuándo?
  - En la creación de un pago, el plugin envía a la API de Khipu (https://payment-api.khipu.com): monto, moneda, asunto, correo del comprador, orden/ID interno y las URLs de retorno y de notificación necesarias para procesar el pago.
  - En modo Embebido, el navegador del comprador carga https://js.khipu.com/v1/kws.js para mostrar el pago dentro de la tienda.
  - En la consulta de un pago, se solicita el estado del pago usando el identificador de pago devuelto por la API.

- ¿Por qué?
  - Es necesario para iniciar y confirmar transacciones de pago dentro del flujo de WooCommerce.

- ¿Dónde puedo revisar las políticas?
  - Términos del servicio de Khipu: https://khipu.com
  - Política de privacidad de Khipu: https://khipu.com

 - ¿A quién contacto en caso de dudas o problemas?
  - En caso de cualquier problema con el plugin y su configuración, puedes escribirnos a soporte@khipu.com