# Manual corto por rol

Trazabilidad de pedidos especiales de Aceros el Águila. Cada persona entra con su **usuario** (no con correo) y
solo ve lo que le toca.

En el **Inicio** aparece arriba lo que tienes por atender, ordenado por fecha prometida:
lo vencido y lo de hoy primero.

<br>

## El recorrido de un pedido

```
EN EXPERTOS → COBRADO → PRODUCIDO → ENVIADO A CEDIS → VALIDADO → EN CEDIS / ENVIADO A CLIENTE / ENVIADO A SUCURSAL → (EN SUCURSAL) → ENTREGADO
```

| Estatus | Quién lo mueve | Qué pasó |
|---|---|---|
| EN EXPERTOS | Cajero o Sucursal | El traspaso se registró en la app; falta ligarlo con el ticket cobrado |
| COBRADO | Producción | El ticket se validó; producción ya puede fabricar |
| PRODUCIDO | Producción | Etiqueta, peso y fotos listos; falta despacharlo a CEDIS |
| ENVIADO A CEDIS | CEDIS | Va en camino; CEDIS lo recibe escaneando la etiqueta |
| VALIDADO | CEDIS | Recibido; falta decidir cómo sale |
| EN CEDIS / ENVIADO A CLIENTE / ENVIADO A SUCURSAL | CEDIS, o Cajero/Sucursal | Según la forma de entrega que eligió la caja |
| ENTREGADO | — | Entregado con acuse firmado; la venta queda marcada como entregada en Microsip |
| CANCELADO | — | El traspaso se canceló en AdminExpertos. Solo pasa mientras está EN EXPERTOS |

La app **nunca cancela por su cuenta**: lee la cancelación que se hizo en AdminExpertos (cada 5 minutos y al abrir el pedido).

---

<br>

## Cajero y Sucursal

Los roles **Cajero** y **Sucursal** hacen lo mismo: el personal de la sucursal liga la venta, recibe el pedido
y lo entrega al cliente. Los dos solo ven los pedidos de **su sucursal**.

### Ligar la venta

1. **Captura el traspaso** en AdminExpertos o en Microsip (concepto *TRASPASO DE SALIDA*). En menos de un minuto aparece solo
   en tu *Inicio*, en *Por atender*, con lo que escribiste en la descripción. No hay que buscarlo.
   - Si el traspaso trae varios artículos, el pedido toma el primero (un pedido = un artículo).

2. **Liga el traspaso con la venta.** En el pedido, captura el **folio del ticket** de Microsip. Al salir del campo
   la app revisa que el ticket:
   - exista y esté **cobrado** (no cancelado ni pendiente),
   - sea del **mismo artículo** que el traspaso,
   - venda **la misma cantidad** que el traspaso (ni de más ni de menos),
   - sea un **ticket independiente**, sin productos de línea,
   - no esté ligado ya a otro traspaso.

3. Completa **cliente, teléfono, fecha prometida, forma de entrega** (CEDIS, a domicilio o sucursal) y los
   **cortes** (piezas × medida; deben cuadrar con los metros del traspaso). Con entrega a domicilio pide quién recibe
   y la dirección. Pulsa *Ligar*.

4. **Cambiar datos de entrega**: se puede hasta que el pedido llegue a CEDIS; pide **tu contraseña** y queda en la bitácora.

### Recibir y entregar en sucursal

1. **Recibe** el pedido escaneando la etiqueta.

2. **Avisa al cliente** con *Avisar al cliente por WhatsApp*: abre WhatsApp con el mensaje escrito; tú decides si lo
   envías. (CEDIS tiene el mismo botón cuando el cliente recoge ahí.)

3. **Entrega al cliente**: escanea la etiqueta, nombre de quien recibe y **foto del acuse firmado** (obligatorios).

4. Igual que en CEDIS: si Microsip no se actualizó, usa **Reintentar ahora**.

---

<br>

## Producción

Tres pasos, en orden; el siguiente no se habilita hasta terminar el anterior.

1. **Imprime la etiqueta** (es la orden de producción): piezas y medidas de caja, folio y código de barras.
   Las piezas y medidas no se editan aquí.

2. **Pesa.** Captura el peso de la báscula (o usa el **modo balanza** y los botones de ajuste). Se compara contra el
   peso teórico: debe quedar dentro de **±5 %**. Si se sale, revisa piezas y medidas contra la etiqueta y vuelve a
   pesar. Anota el rollo o lote si aplica.

3. **Sube las dos fotos**: el producto terminado con la etiqueta visible y la báscula. Desde el celular se abre la cámara.

4. **Despacha a CEDIS** escaneando la etiqueta (o tecleando el folio).

---

<br>

## CEDIS

1. **Recibe y valida**: escanea la etiqueta y anota la **zona del patio** (obligatoria si el cliente recoge en CEDIS).

2. **Define cómo sale**, según lo que eligió la caja:
   - *Recoge en CEDIS* → queda EN CEDIS.
   - *A domicilio* → captura **camión y repartidor**.
   - *A sucursal* → se envía a la sucursal.

3. **Entrega** (el cliente recoge, o regresa el repartidor): nombre de quien recibe y **foto del acuse firmado**,
   ambos obligatorios. Con repartidor, confirma que regresó con el acuse.

4. Al entregar, la venta se marca como entregada en Microsip. Si Microsip no responde, el pedido queda entregado
   con un aviso rojo y el botón **Reintentar ahora**.

---

<br>

## Administrador

- Puede hacer **cualquier paso** del flujo, de cualquier sucursal.

- **Usuarios**: todos entran con su **usuario y contraseña de Microsip**; el administrador es **SYSDBA**.
  - *Asignar usuario de Microsip*: elige un usuario de Microsip que todavía no esté en la app. La app sugiere el
    rol según su rol en Microsip (por ejemplo `CAJERO` → Cajero); elige el rol de la app y la sucursal
    (obligatoria para Cajero y Sucursal). No se captura contraseña: es la de Microsip.
  - Los usuarios nuevos y los cambios de contraseña se hacen **en Microsip**. Si a alguien se le da de baja en
    Microsip, ya no entra a la app; *Actualizar desde Microsip* lo marca enseguida (también se revisa en cada acceso).
  - *Editar* cambia nombre, rol y sucursal. SYSDBA siempre es administrador y nadie puede quitarse su propio rol.
  - Abajo está la matriz de **quién puede hacer qué**.

- **Artículos**: el catálogo de Microsip en vivo, solo de consulta. Busca por nombre o clave (no importan
  acentos ni mayúsculas), filtra por estatus y pulsa un artículo para ver sus unidades, peso, todas sus claves y
  cuántos pedidos de la app lo usan.

- **Dispositivos autorizados** (solo SYSDBA y administradores): da de alta cada computadora, tablet o celular con
  su nombre y su dirección MAC, y genera el código de un solo uso que se captura en ese dispositivo. Busca por
  nombre o MAC y filtra por estatus. **Suspender** lo bloquea un tiempo (se puede reactivar); **Dar de baja** y
  **Eliminar** (lo quita de la lista) son definitivos. **Nuevo código** sirve si se borraron los datos del navegador. Abajo está la bitácora de
  dispositivos: altas, cambios, eliminaciones, intentos de uso bloqueados e intentos de entrar sin permiso. Solo aplica cuando la
  autorización de dispositivos está encendida en el servidor.

---

<br>

## Consulta

Solo entra a **Rastreo**: busca un pedido por su **folio exacto** y ve su estatus e historial, sin nombres del
personal, pesos, ventas ni evidencias. No modifica nada.

---

<br>

## Preguntas frecuentes

| Problema | Qué hacer |
|---|---|
| "No se pudo consultar Microsip" | Microsip o la red no responde. Espera unos minutos e intenta de nuevo |
| "El ticket es de otro artículo" | El pedido especial se vende en un ticket del mismo artículo del traspaso |
| "Deben ser la misma cantidad" | El ticket vende una cantidad distinta a la del traspaso: corrige la venta o el traspaso en Microsip |
| "Trae productos de línea" | Se vende en un ticket aparte, solo con el pedido especial |
| El peso no pasa | Está fuera de ±5 %: revisa piezas y medidas contra la etiqueta y vuelve a pesar |
| "Ese código no es de este pedido" | La etiqueta escaneada es de otro pedido; revisa el folio |
| Aviso rojo "La venta no se actualizó en Microsip" | El pedido sí se entregó; pulsa *Reintentar ahora* más tarde |
| No veo un pedido | Cajero y Sucursal solo ven su sucursal; pide al administrador revisar tu sucursal |
