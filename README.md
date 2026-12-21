# Khipu for WooCommerce

## Instalación

1. Descargar el archivo woocommerce-khipu-gateway.zip, el cual contiene el plugin WooCommerce Khipu para WordPress.
2. Abrir en el navegador el administrador de tu tienda WooCommerce e ingresar con tu usuario y clave de administrador.
3. En el menú ir a “Plugins”, luego clic en “Añadir nuevo” y seleccionar “Añadir plugins”.
4. Examina y sube el archivo que descargaste en el paso 1, luego clic en “Volver a la página de plugins” y activarlo.
5. Buscamos el plugin instalado llamado “Khipu” en Woocommerce->Ajustes->Pagos y presionamos el botón “Configuración”.
6. Ahora accede a tu cuenta de Khipu aquí, luego haz clic en “Opciones de la cuenta”, dirígete a la última sección “Para integrar Khipu a tu sitio web” y busca ahí tu Id de cobrador y la llave.
7. Copia el Id de cobrador, vuelve a la página de administración de WooCommerce y pégalo en el campo “Id cobrador”.
8. Repite el paso 7, pero esta vez copiando y pegando la “Llave secreta” y luego presiona “Guardar cambios”.
9. En la misma sección, crea un nuevo API KEY y repite el paso anterior, copiando y pegando en el formulario de configuración del plugin.
10. Guarda los cambios: el plugin trae los medios de pago de tu cuenta a la tabla «Medios de pago», una fila por medio. En cada fila eliges si está activo, el nombre que ve el comprador en el checkout (por defecto «Khipu - {medio}», hasta 60 caracteres), su descripción y, con el interruptor «Embebido», si se paga dentro de tu tienda (izquierda, por defecto) o en el sitio de Khipu (derecha). El modo Embebido aplica a la transferencia simplificada y al pago por QR (LigoPay en Perú, NAVE en Argentina); la transferencia manual siempre va por redirección. En soles, LigoPay se ofrece hasta 500 soles y la transferencia manual solo sobre 500 soles. Si Khipu habilita un medio nuevo en tu cuenta, aparece en la tabla como «Nuevo, sin habilitar» y no se muestra en el checkout hasta que lo actives y guardes. Si un medio deja de estar en tu cuenta, su fila se conserva y no se ofrece hasta que Khipu lo vuelva a habilitar. Al actualizar desde una versión anterior, la tabla se arma sola con la configuración que tenías, así que el checkout queda igual.

## Medios de pago

Cada medio activo de tu cuenta Khipu aparece en el checkout como un medio de pago propio, con el nombre y la descripción de su fila. Los medios de pago se ordenan solos: transferencia simplificada primero y transferencia manual al final.

| País | Moneda | Medios |
|---|---|---|
| Chile | CLP | Transferencia simplificada, Transferencia manual |
| Perú | PEN | Transferencia manual, LigoPay |
| Argentina | ARS | Transferencia simplificada, Pago por QR (NAVE), Transferencia manual |

Salvo el corte de 500 soles entre LigoPay y la transferencia manual, el plugin no aplica reglas por moneda ni por país: lo que decide es tu cuenta. En PEN y ARS configura 2 decimales en WooCommerce; el panel avisa si están en 0.

## Pago y avisos de Khipu

- La página de pago de un pedido de un cliente registrado solo se muestra con la sesión de ese cliente, y solo con esa sesión se puede cancelar el pago desde la ventana de Khipu. Es la misma regla de la página «Pagar pedido» de WooCommerce. Sin sesión se le pide iniciarla; con la sesión de otro cliente se muestra un aviso sin datos del pedido. Los pedidos de invitado se pagan con el enlace del pedido, como siempre.
- Si Khipu avisa el pago de un cobro distinto del último que se creó para el pedido (por ejemplo, uno anterior que el comprador pagó igual), el plugin consulta ese cobro a Khipu. Solo marca el pedido como pagado si el cobro es de tu cuenta, está pagado y corresponde a ese pedido, monto y moneda, y deja una nota en el pedido. En cualquier otro caso el pedido no cambia y queda registrado en el log de WooCommerce (fuente `khipu`). Si el pedido se pagó así, el último cobro creado se consulta a Khipu y, si sigue pendiente, se elimina; si ya está pagado o no se puede consultar, no se toca y queda una nota.
- Cuando un pedido de Khipu se cancela (por vencimiento de la retención de stock o a mano), su cobro se elimina en Khipu si sigue pendiente, para que no se pueda pagar. Si ya está pagado, en verificación o no se puede consultar, no se toca y queda una nota en el pedido. La cancelación nunca se bloquea por esto.
- Si Khipu confirma un pago cuando el pedido ya está cancelado (por ejemplo, porque venció la retención de stock), el pedido no se reactiva: sigue cancelado, el pago no se registra, el stock no se toca y el comprador no recibe correos. Queda una nota con el código del cobro y el monto, y se envía un correo al administrador de la tienda (al destinatario del correo «Nuevo pedido» o, si no hay, al correo del administrador de WordPress) con el número de pedido, el cobro, el monto y la nota, para que decidas si entregas lo pagado con un pedido nuevo o devuelves el dinero. Si el correo no se puede enviar, queda en el log (fuente `khipu`).
- Si un pedido ya pagado recibe el aviso de otro cobro pagado (por ejemplo, el comprador pagó dos veces), el pedido no cambia y queda una nota con los dos cobros y el monto, una vez por cobro, para que revises si corresponde devolver uno de los pagos. Un cobro distinto del último creado se confirma antes con Khipu.

## Actualizar desde versiones anteriores a 4.3.0

Esas versiones guardaban una configuración por pasarela, con la llave y la API key; las versiones 3.0 y 3.1, y las anteriores a 3.0, guardaban el Id de cobrador y la llave en otras opciones. El plugin ya no las usa: se elimina sola en cuanto el panel de Khipu tiene Id de cobrador, llave y API key (al guardar el panel o al entrar al administrador).

## Disclaimer

Este plugin no está afiliado ni respaldado por Automattic Inc. o por la marca WooCommerce. 'woocommerce-khipu-gateway' es una marca registrada de Automattic Inc.

## Soporte

En caso de cualquier problema con el plugin y su configuración, puedes escribirnos a soporte@khipu.com