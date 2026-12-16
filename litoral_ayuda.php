<?php
// Ayuda › Preguntas frecuentes. El contenido es fijo y viaja con cada versión del sistema.
// Cada pregunta: tema, pantallas donde aplica ('de', ids de litoral_menu_base: el botón "?" de esa pantalla abre solo esas),
// 'admin' => true si es solo para el Administrador. En la respuesta, [texto](item-id) es un enlace a esa pantalla.
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    http_response_code(403);
    exit('Acceso denegado');
}

const LITORAL_AYUDA_TEMAS = [
    'general' => 'Uso general',
    'alta' => 'Cómo dar de alta',
    'fac' => 'Facturación',
    'mp' => 'Transferencias y Mercado Pago',
    'fis' => 'Impresora fiscal',
    'caja' => 'Cajas',
    'cc' => 'Cuentas corrientes',
    'stock' => 'Artículos, precios y stock',
    'otros' => 'Compras, bancos e IVA',
    'admin' => 'Administración',
];

function litoral_ayuda_preguntas()
{
    return [
        // ---------- Uso general ----------
        ['tema' => 'general', 'de' => [], 'p' => '¿Cómo entro a Litoral?',
            'r' => 'Con el acceso directo **Litoral** del escritorio (o la dirección que te pasaron), con tu usuario y clave. Si te olvidaste la clave, el Administrador la cambia en [Usuarios](usuarios).'],
        ['tema' => 'general', 'de' => [], 'p' => 'No veo una opción del menú que necesito.',
            'r' => 'Tu perfil no la tiene habilitada. Pedile al Administrador que la habilite en [Perfiles](perfiles); se ve al recargar la página, sin volver a entrar.'],
        ['tema' => 'general', 'de' => [], 'p' => 'La pantalla no carga o dice "No se pudo abrir la base".',
            'r' => 'La PC servidor está apagada, o esta PC no está en la misma red. Revisá que el servidor esté prendido y que tengas red. El Administrador puede ver qué falla en [Diagnóstico](diagnostico).'],
        ['tema' => 'general', 'de' => ['fac-emitir', 'fac-fiscal', 'fac-registrar'], 'p' => '¿Qué teclas rápidas hay?',
            'r' => "En Emitir factura: **F8** graba, **F1** cambia a comprobante interno, **F9** remito, **F10** nota de crédito, **F2** texto extra del renglón (si está habilitado en Parámetros) y **Enter** pasa al campo siguiente.\nEn las demás pantallas, **Enter** también avanza de campo."],
        ['tema' => 'general', 'de' => [], 'p' => '¿Qué pasa si se corta internet?',
            'r' => "Litoral sigue funcionando en la red del local: comprobantes internos, caja, stock y cuentas corrientes.\nNo se puede pedir el CAE de la factura electrónica ni cobrar con el QR de Mercado Pago. Para facturar sin internet está [Emitir factura fiscal](fac-fiscal), si el local tiene impresora fiscal. Las transferencias de Mercado Pago se validan con el número de operación cuando vuelve internet."],
        ['tema' => 'general', 'de' => [], 'p' => '¿Puedo entrar desde el celular o desde mi casa?',
            'r' => 'Sí, si el servidor está publicado en internet: se entra con el navegador. Desde afuera funciona todo menos la impresora fiscal por USB, que solo imprime entrando desde la PC que la tiene, por la red del local.'],

        // ---------- Cómo dar de alta ----------
        ['tema' => 'alta', 'de' => [], 'p' => '¿Cómo doy de alta algo (un cliente, un artículo, un proveedor…)?',
            'r' => "Todas las pantallas de carga funcionan igual: tocá **Agregar**, completá los campos obligatorios (los que tienen asterisco) y tocá **Grabar**. Para cambiar uno existente, buscalo, elegilo y tocá **Modificar**. Los campos están bloqueados hasta que tocás Agregar o Modificar.\nDónde se carga cada cosa:\n- [Clientes](clientes), [Proveedores](proveedores), [Vendedores](vendedores) y [Cobradores](cobradores).\n- [Artículos](articulos-abm), [Kits de artículos](kits), [Clasificación](clasificacion) y [Unidades de medida](unidades).\n- [Definición de listas](listas) de precios.\n- [ABM Cajas](caja-abm) y [Conceptos de caja](caja-conceptos).\n- [Usuarios](usuarios) y [Perfiles](perfiles).\n- [Talonarios](talonarios) y [Sucursales](sucursales).\n- [Condiciones de venta](condiciones-venta), [Zonas de clientes](zonas), [Tarjetas](tarjetas) y [Bancos](bancos-tab).\nSi una opción no aparece en tu menú, tu perfil no la tiene habilitada."],
        ['tema' => 'alta', 'de' => ['clientes'], 'p' => '¿Cómo doy de alta un cliente?',
            'r' => "En [Clientes](clientes) tocá **Agregar**. Si en Parámetros generales el código es automático, lo pone el sistema al grabar.\nLo importante para facturar:\n- **Condición de IVA** y **tipo y número de documento**: definen si le corresponde factura A o B (para la A, CUIT de 11 dígitos).\n- **Lista de precios** y **condición de venta**.\n- **Cuenta corriente** y **crédito máximo** (0 = sin crédito), si le vas a vender a cuenta."],
        ['tema' => 'alta', 'de' => ['articulos-abm', 'listas-precios'], 'p' => '¿Cómo doy de alta un artículo?',
            'keys' => 'precio venta lista defina definir no tiene precio',
            'r' => "1. En [Artículos](articulos-abm) tocá **Agregar** y completá código (o automático), descripción, tasa de IVA, costo y margen.\n2. El precio de venta **no se carga en el artículo**: pasá por [Actualizar lista de precios](listas-precios) para que se calcule. Hasta entonces, Emitir factura dice \"no tiene precio en la lista\".\n3. El stock entra con [Cargar comprobante de proveedor](compras-carga) o con [Ingresos manuales](stock-ingreso).\nSi el artículo lleva número de serie, tildá **Usa número de serie** antes de cargarle stock."],
        ['tema' => 'fac', 'de' => ['fac-emitir', 'articulos-abm', 'listas-precios', 'listas'], 'p' => 'Puse el precio en el artículo pero al vender dice que defina / no tiene precio en la lista.',
            'keys' => 'defina lista precios no tiene precio vender articulo actualice actualizar',
            'r' => "El costo y el margen se cargan en [Artículos](articulos-abm), pero el **precio de venta vive en la lista**. Después de alta o de cambiar costo/margen hay que pasar por [Actualizar lista de precios](listas-precios) (o al menos recalcular ese artículo). Hasta que la lista tenga precio, Emitir factura no lo deja vender.\nTambién revisá que el [cliente](clientes) tenga una lista asignada y que esa lista exista en [Definición de listas](listas)."],
        ['tema' => 'fac', 'de' => ['fac-emitir', 'articulos-abm', 'stock-ingreso'], 'p' => '¿Por qué no puedo vender un artículo?',
            'keys' => 'no puedo vender articulo bloqueado stock inactivo precio lista',
            'r' => "Lo más común:\n- **Sin precio en la lista**: el precio no se carga solo en el artículo; hay que [Actualizar lista de precios](listas-precios).\n- **Artículo inactivo** o mal cargado: revisalo en [Artículos](articulos-abm).\n- **Sin stock** y el local controla stock: no deja egresar (ingresá mercadería o ajustá en [Ingresos manuales](stock-ingreso)).\n- **Kit sin armar** o sin componentes: [Kits de artículos](kits).\n- **Perfil** sin permiso de Emitir: [Perfiles](perfiles).\n- **Caja cerrada**: [Apertura / Cierre](caja-apertura)."],
        ['tema' => 'alta', 'de' => ['articulos-importar', 'articulos-abm'], 'p' => '¿Cómo cargo o actualizo muchos artículos juntos desde Excel?',
            'r' => "1. En [Importar artículos](articulos-importar) tocá **Descargar planilla modelo** (arriba a la derecha): es un Excel con los encabezados y 2 artículos de ejemplo; reemplazalos por los tuyos. Si querés modificar los que ya tenés, bajá **los artículos actuales**.\n2. Guardala (Excel .xlsx; también se acepta .csv), elegila y tocá **Revisar planilla**: muestra fila por fila qué es nuevo, qué cambia y qué tiene error. Todavía no se grabó nada.\n3. Elegí si los códigos que ya existen se saltean o se actualizan. Al actualizar, las celdas vacías no cambian nada.\n4. Tocá **Importar**: se graba todo junto; las filas con error quedan afuera para corregirlas.\nProveedor, clasificación y unidad tienen que existir antes. El stock no se importa (va por Compras o Movimientos de stock) y después hay que pasar por [Actualizar lista de precios](listas-precios) para que tengan precio de venta."],
        ['tema' => 'alta', 'de' => ['articulos-abm', 'parametros', 'fac-emitir'], 'p' => '¿Cómo vendo un artículo en dos unidades (kilo y unidad, lata y litro)?',
            'r' => "1. En [Parámetros generales](parametros) tildá **Trabaja con 2 unidades de medida**.\n2. En el artículo tildá **2da unidad de medida**, elegí la unidad 2 y cargá la equivalencia: **1 unidad 2 = cuántas unidades 1**. Clavos con stock en kilos: 1 unidad = 0.005 kg. Pintura con stock en latas de 4 litros: 1 litro = 0.25 lata.\n3. El stock y la lista de precios quedan en la unidad 1. El precio de la unidad 2 sale solo (precio 1 × equivalencia); con **Ajuste precio UM 2 %** lo subís (suelto más caro) o lo bajás.\n4. En Emitir factura, con el artículo cargado, la tecla **U** en Cantidad (o el selector de U.M.) cambia la unidad. Vender 50 clavos descuenta 0,25 kg.\nNo aplica a artículos con número de serie ni a kits. Compras e ingresos de stock se cargan en la unidad 1."],
        ['tema' => 'alta', 'de' => ['proveedores'], 'p' => '¿Cómo doy de alta un proveedor?',
            'r' => 'En [Proveedores](proveedores) tocá **Agregar**: código, razón social, condición de IVA y CUIT. Si le hacés retenciones (Ingresos Brutos, municipal o Ganancias), se marcan ahí. Después ya lo podés usar en [Cargar comprobante de proveedor](compras-carga) y en [Órdenes de pago](ccp-op).'],
        ['tema' => 'alta', 'de' => ['kits', 'articulos-abm'], 'p' => '¿Cómo doy de alta un kit?',
            'r' => "1. En [Artículos](articulos-abm) dalo de alta como un artículo más, con el tilde **Kit**. Queda inactivo.\n2. En [Kits de artículos](kits) cargá sus componentes y cantidades, y habilitalo.\n3. En la misma pantalla poné cuántos kits armados hay: los componentes pasan a comprometidos y ya se puede vender."],
        ['tema' => 'alta', 'de' => ['caja-abm'], 'p' => '¿Cómo creo una caja nueva?',
            'r' => 'En [ABM Cajas](caja-abm) tocá **Agregar**, poné código y nombre, y sumale los usuarios con **Agregar usuario**. Cada usuario pertenece a una sola caja: lo que cobra al facturar entra en esa caja. Después se abre en [Apertura / Cierre](caja-apertura).'],
        ['tema' => 'alta', 'de' => ['listas'], 'p' => '¿Cómo agrego una lista de precios?',
            'r' => 'En [Definición de listas](listas). Cada lista es una columna de precio del artículo y la lista 1 es la base. Se arma **sobre costo** (costo + margen del artículo) o **sobre la lista 1**, con una variación (negativa = descuento, por ejemplo -10 para mayoristas). Después calculá los precios con [Actualizar lista de precios](listas-precios) y asignale la lista a cada cliente.'],
        ['tema' => 'alta', 'de' => ['talonarios'], 'p' => '¿Cómo doy de alta un talonario o un punto de venta?',
            'r' => 'En [Talonarios](talonarios) tocá **Agregar**: sucursal, código, descripción, letra, punto de venta y la numeración (desde, hasta y actual). Tildá **Fiscal / electrónico** si es de factura electrónica o de impresora fiscal. El punto de venta electrónico además tiene que estar dado de alta en ARCA.'],
        ['tema' => 'alta', 'de' => ['caja-conceptos', 'caja-mov'], 'p' => '¿Cómo agrego un concepto de gasto o de ingreso de caja?',
            'r' => 'En [Conceptos de caja](caja-conceptos) tocá **Agregar**. Después aparece para elegir en [Movimientos manuales](caja-mov).'],

        // ---------- Facturación ----------
        ['tema' => 'fac', 'de' => ['fac-emitir'], 'p' => '¿Por qué no me deja elegir factura A o B?',
            'r' => "La letra la fijan las normas de ARCA según la condición de IVA de la empresa y del cliente:\n- Empresa Responsable Inscripta: **A** a inscriptos y monotributistas, **B** al resto.\n- Empresa monotributista o exenta: siempre **C**.\nSi el cliente no tiene una condición de IVA válida, solo deja hacer comprobante interno. Se corrige en la ficha del [cliente](clientes)."],
        ['tema' => 'fac', 'de' => ['fac-emitir', 'clientes'], 'p' => 'Me pide un CUIT válido para la factura A.',
            'r' => 'La factura A exige CUIT de 11 dígitos con el dígito verificador correcto. Revisalo en la ficha del [cliente](clientes) (tipo de documento C.U.I.T.).'],
        ['tema' => 'fac', 'de' => ['fac-emitir'], 'p' => 'ARCA rechazó la factura. ¿Se grabó algo?',
            'r' => "No. Si ARCA no autoriza (no da CAE), no se graba nada: ni stock, ni caja, ni cuenta corriente.\nLeé el mensaje de ARCA: suele ser un dato del cliente, la fecha o que el servicio de ARCA no responde (probá de nuevo en unos minutos). Sin internet, usá la factura fiscal o un comprobante interno."],
        ['tema' => 'fac', 'de' => ['fac-emitir', 'fac-ver'], 'p' => 'Aparece "PRUEBA" o la factura dice "SIN VALIDEZ FISCAL".',
            'r' => 'El sistema está conectado a ARCA en modo homologación (prueba): los CAE no tienen validez fiscal. El Administrador lo pasa a Producción en [Certificado y conexión](certificado), con el certificado de producción.'],
        ['tema' => 'fac', 'de' => ['fac-emitir', 'fac-fiscal'], 'p' => '¿Cómo hago una nota de crédito?',
            'r' => 'En Emitir factura cargá el cliente y apretá **F10**: aparecen sus comprobantes con saldo. Elegí uno; podés bajar cantidades o quitar renglones (nota de crédito parcial) y grabás. La mercadería vuelve al stock y, si la factura fue a cuenta corriente, se acredita ahí. Solo se hacen notas de crédito de comprobantes existentes.'],
        ['tema' => 'fac', 'de' => ['fac-emitir'], 'p' => '¿Cómo hago un remito y después lo facturo?',
            'r' => "En Emitir factura, con el cliente cargado, **F9** cambia a remito: descuenta el stock y no cobra.\nCuando facturás a ese cliente aparece \"tiene remitos sin facturar\" con el botón **Elegir remitos**. Los renglones del remito entran a su precio y **no vuelven a descontar stock**."],
        ['tema' => 'fac', 'de' => ['fac-emitir'], 'p' => '¿Qué es el comprobante interno (F1)?',
            'r' => 'Es un pedido interno, sin ARCA y sin validez fiscal. Descuenta stock y entra en la caja o en la cuenta corriente igual que una factura. Si está configurado, se imprime en la comandera.'],
        ['tema' => 'fac', 'de' => ['fac-registrar'], 'p' => 'Hice una factura por fuera del sistema. ¿Cómo la cargo?',
            'r' => 'Con [Registrar comprobante](fac-registrar): elegís el talonario, ponés el número y el CAE, y cargás los renglones. **Consultar en ARCA** trae la fecha y el CAE y avisa si el total no coincide. Mueve stock, caja y cuenta corriente igual que Emitir.'],
        ['tema' => 'fac', 'de' => ['fac-emitir', 'fac-registrar'], 'p' => 'Dice que faltan números o que ARCA va adelantado.',
            'r' => 'Hay comprobantes autorizados en ARCA que no están cargados en Litoral (hechos desde otra PC o desde la web de ARCA). Cargalos con [Registrar comprobante](fac-registrar); hasta entonces no deja grabar en ese talonario, para que la numeración no se mezcle.'],
        ['tema' => 'fac', 'de' => ['fac-ver'], 'p' => '¿Cómo reimprimo o mando por mail una factura?',
            'r' => 'En [Ver facturas emitidas](fac-ver) buscala y abrila: **Imprimir** genera el PDF y **Enviar por correo** la manda al mail del cliente (se puede cambiar para ese envío). Para mandar mails tiene que estar configurado el [Correo de envío](correo-envio).'],
        ['tema' => 'fac', 'de' => ['fac-emitir'], 'p' => 'No me deja dar ese descuento o cambiar el precio.',
            'r' => 'Los topes de descuento general y de bonificación por renglón los fija el Administrador en [Parámetros generales](parametros) (solapa Precios), para la empresa o para cada usuario. **0 = no permite**. Si está tildado "solo aumentos", el precio se puede subir pero no bajar. Se usa un solo tipo de descuento por factura.'],
        ['tema' => 'fac', 'de' => ['fac-emitir', 'kits'], 'p' => 'No me deja vender un kit por falta de stock.',
            'r' => 'Los kits se venden **armados**: primero hay que armarlos en [Kits de artículos](kits) (eso pasa los componentes a comprometidos). Al facturar se controla el stock de kits armados.'],
        ['tema' => 'fac', 'de' => ['fac-emitir', 'caja-apertura'], 'p' => 'Al facturar me pide abrir la caja.',
            'r' => 'Para facturar tenés que tener tu caja abierta en [Apertura / Cierre](caja-apertura). Si el cierre de caja es por turno, tiene que ser la caja del turno de esa hora.'],
        ['tema' => 'fac', 'de' => ['fac-emitir'], 'p' => 'No me deja mandar a cuenta corriente.',
            'r' => 'El saldo del cliente más esta factura supera su crédito máximo (en la ficha del cliente; **0 = sin crédito**). Cobrá con otro medio o pedile al Administrador que revise el crédito del cliente.'],
        ['tema' => 'fac', 'de' => ['fac-emitir'], 'p' => '¿Por qué la factura suma percepciones?',
            'r' => 'Al cliente inscripto o monotributista que tiene asignado un régimen de percepción (Ingresos Brutos o municipal) en su ficha, el sistema le calcula la percepción sola y la informa a ARCA. Si no corresponde, se corrige en la ficha del cliente (exención o régimen).'],

        // ---------- Transferencias y Mercado Pago ----------
        ['tema' => 'mp', 'de' => ['fac-emitir'], 'p' => '¿Cómo cobro con el QR de Mercado Pago?',
            'r' => 'En el cobro poné el importe en **Transferencia** y tocá **Generar QR**. El cliente escanea el QR impreso de la caja o el de la pantalla y paga. Litoral detecta el pago solo y habilita grabar. Si Mercado Pago no está habilitado, la transferencia se carga solo con el importe.'],
        ['tema' => 'mp', 'de' => ['fac-emitir', 'mp-validar'], 'p' => 'El cliente pagó pero venció el QR o se cortó internet.',
            'r' => "Pedile el comprobante, poné el **número de operación** y tocá **Validar**. Litoral verifica en Mercado Pago que el pago esté aprobado, que sea a la cuenta del negocio, que el importe coincida y que no se haya usado antes.\nSi no hay internet, grabalo cuando vuelva."],
        ['tema' => 'mp', 'de' => ['fac-emitir', 'mp-validar'], 'p' => 'Dice "operación ya usada" o "importe distinto".',
            'r' => '**Ya usada**: ese pago ya está registrado en otro comprobante y no se puede usar dos veces. **Importe distinto**: lo pagado no es igual a lo que se está cobrando; revisá el importe de la transferencia o el número de operación.'],
        ['tema' => 'mp', 'de' => ['fac-emitir'], 'p' => 'El cliente transfirió a una cuenta de banco, no a Mercado Pago.',
            'r' => 'Tildá **"Fue a otra cuenta de banco"**: se graba solo el importe, como una transferencia común, sin validar con Mercado Pago.'],
        ['tema' => 'mp', 'de' => ['mp-movs'], 'p' => '¿Dónde veo lo que entró por Mercado Pago?',
            'r' => 'En [Últimos movimientos](mp-movs) (con el comprobante de Litoral al que quedó vinculado cada pago) y en el Inicio, renglón "Transferencias · por Mercado Pago".'],
        ['tema' => 'mp', 'de' => ['mp-config'], 'admin' => true, 'p' => 'Se perdió o se rompió el QR impreso de una caja.',
            'r' => 'Se reimprime desde [Cuenta y cajas QR](mp-config), sección "QR impresos de las cajas". Es siempre el mismo QR de esa caja.'],
        ['tema' => 'mp', 'de' => ['mp-config'], 'admin' => true, 'p' => '¿Cómo paso Mercado Pago de prueba a la cuenta real?',
            'r' => 'En [Cuenta y cajas QR](mp-config) volvé al paso 2 con el Access Token de las credenciales de producción de la cuenta real y repetí los pasos 3 a 5 (armar cajas, cobro de prueba, habilitar).'],

        // ---------- Impresora fiscal ----------
        ['tema' => 'fis', 'de' => ['fac-fiscal'], 'p' => '¿Cuándo uso la factura fiscal?',
            'r' => 'Cuando no hay internet o ARCA no responde, si el local tiene impresora fiscal. [Emitir factura fiscal](fac-fiscal) imprime el tique y el número lo da la impresora. Para todo lo demás se usa la factura electrónica.'],
        ['tema' => 'fis', 'de' => ['fac-fiscal', 'fis-cierre-x', 'fis-cierre-z'], 'p' => 'Dice "No se detecta la impresora".',
            'r' => "- **Hasar en red**: que esté encendida, con el cable de red y en la misma red.\n- **Epson por USB**: que esté encendida y conectada, que el **Puente Epson** esté abierto en esa PC (ícono junto al reloj), que entres desde esa PC por la red del local (no por internet) y que no haya otro programa usando la impresora.\nDespués tocá **Detectar impresora**."],
        ['tema' => 'fis', 'de' => ['fis-cierre-x', 'fis-cierre-z'], 'p' => '¿Qué diferencia hay entre el cierre X y el Z?',
            'r' => "**Informe X**: muestra lo acumulado en la jornada sin cerrarla. Se puede hacer las veces que haga falta.\n**Cierre Z**: cierra la jornada fiscal; es obligatorio una vez por día y no se puede deshacer. Si la jornada quedó abierta de otro día, hacé el Z antes de facturar."],
        ['tema' => 'fis', 'de' => ['fac-fiscal'], 'p' => 'Quedaron "comprobantes sin resolver" en la impresora.',
            'r' => 'Se cortó algo mientras imprimía. En [Emitir factura fiscal](fac-fiscal) tocá **Resolver pendientes**: el sistema le pregunta a la impresora si el tique salió y lo graba con su número, o lo anula si no salió. Nunca inventa números.'],
        ['tema' => 'fis', 'de' => ['fac-fiscal'], 'p' => 'La impresora dice que tiene un comprobante abierto.',
            'r' => 'Quedó un tique a medio imprimir. En [Emitir factura fiscal](fac-fiscal) tocá **Cancelar comprobante abierto** y volvé a hacer la factura.'],
        ['tema' => 'fis', 'de' => ['fac-fiscal', 'fis-cierre-x'], 'p' => 'Dice "MODO ENTRENAMIENTO".',
            'r' => 'La impresora está en modo de prueba: lo que imprime no tiene validez fiscal. Lo cambia el técnico de la impresora.'],
        ['tema' => 'fis', 'de' => ['fac-fiscal', 'fis-config'], 'p' => 'Dice que mi usuario no tiene impresora fiscal asignada.',
            'r' => 'Cada usuario que factura en fiscal tiene asignada su impresora. El Administrador la asigna en [Impresoras fiscales](fis-config), abajo, en los puestos.'],

        // ---------- Cajas ----------
        ['tema' => 'caja', 'de' => ['caja-apertura', 'caja-cerrar', 'caja-turnos', 'parametros'], 'p' => '¿Qué tipos de cierre de caja tiene el sistema?',
            'r' => "Dos. Se elige en [Parámetros generales](parametros) › Facturación › Cierre de caja, y vale para toda la empresa:\n- **Por día**: una caja por fecha. Al cerrarla en [Apertura / Cierre](caja-apertura) se abre sola la del día siguiente con el efectivo que quedó. Solo la primera vez se abre a mano.\n- **Por turno**: los horarios se cargan en [Turnos](caja-turnos). Cada usuario abre la caja del turno que corresponde a la hora y la cierra al terminar con [Cerrar caja (turno)](caja-cerrar). Fuera de horario no se factura. Esos dos menús aparecen solo con Por turno.\nEn los dos modos cada apertura lleva un número de caja correlativo, y el [Detalle de caja](caja-detalle) filtra por ese número o por fechas.\nNo confundir con los cierres **X** y **Z**: esos son de la impresora fiscal."],
        ['tema' => 'caja', 'de' => ['caja-turnos'], 'p' => '¿Cómo cargo los turnos de caja?',
            'r' => 'En [Turnos](caja-turnos), con el horario de cada uno. Un turno puede cruzar la medianoche (por ejemplo 22:00 a 06:00). Sin turnos cargados no se controla el horario. El menú aparece solo si el cierre de caja está en **Por turno** en [Parámetros generales](parametros).'],
        ['tema' => 'caja', 'de' => ['caja-apertura', 'caja-cerrar'], 'p' => '¿Cómo abro y cierro la caja?',
            'r' => "En [Apertura / Cierre](caja-apertura).\n- **Por día**: al cerrar, se abre sola la del día siguiente con el efectivo que rendiste.\n- **Por turno**: se abre la caja de cada turno y se cierra con Cerrar caja (turno).\nAl cerrar se rinde el efectivo: contás los billetes, el sistema compara y emite el comprobante en PDF. El modo lo elige el Administrador en Parámetros generales."],
        ['tema' => 'caja', 'de' => ['caja-apertura', 'caja-cerrar'], 'p' => '¿Cómo rindo el efectivo al cerrar la caja?',
            'r' => "En [Apertura / Cierre](caja-apertura), debajo de la jornada, está el **arqueo de billetes**: cargá cuántos billetes de cada valor hay (100, 200, 500, 1.000, 2.000, 10.000 y 20.000) y las monedas. El total pasa solo a **Efectivo a rendir**; también podés escribirlo directo. El sistema lo compara con el efectivo que calculó y muestra la diferencia. Al tocar **Cerrar caja** se genera el comprobante en PDF."],
        ['tema' => 'caja', 'de' => ['caja-apertura', 'caja-cerrar'], 'p' => '¿Qué pasa si al cerrar me falta o me sobra plata?',
            'r' => "El sistema guarda la diferencia en el cierre: **faltante** si rendiste menos que el sistema, **sobrante** si rendiste más. Queda en el comprobante, en [Comprobantes de caja](caja-comprobantes) y en el [Detalle de caja](caja-detalle). La caja siguiente abre con lo que rendiste (el efectivo real), no con el del sistema. Podés anotar el motivo en Observación."],
        ['tema' => 'caja', 'de' => ['caja-apertura', 'caja-mov'], 'p' => '¿Qué hago con los cheques y las transferencias al cerrar la caja?',
            'r' => "En el cierre solo se rinde el efectivo. Los cheques y las transferencias se envían a la caja central con un movimiento en [Movimientos manuales](caja-mov) (concepto de rendición, por ejemplo 7 · Rendición de dinero), cargando el importe en **Cheques** y/o **Transferencia**. Salen de tu caja, entran en la central y se emite el comprobante en PDF. Si quedan valores sin enviar, Apertura / Cierre te avisa."],
        ['tema' => 'caja', 'de' => ['caja-comprobantes'], 'p' => '¿Cómo reimprimo un comprobante de cierre o de movimiento de caja?',
            'r' => "En [Comprobantes de caja](caja-comprobantes): filtrá por tipo, caja o fechas y tocá **Reimprimir**. Abre el mismo PDF que se emitió, marcado como reimpresión; el sistema cuenta cuántas veces se reimprimió."],
        ['tema' => 'caja', 'de' => ['caja-apertura'], 'p' => 'Ayer me olvidé de cerrar la caja.',
            'r' => 'Con cierre por día se puede seguir facturando: cada venta queda con su fecha. Cerrala cuando puedas en [Apertura / Cierre](caja-apertura), que avisa "no se cerró". Con cierre por turno no deja abrir otra si quedó una abierta de otro día: primero cerrá la vieja.'],
        ['tema' => 'caja', 'de' => ['caja-mov'], 'p' => '¿Cómo registro un gasto, un retiro o un ingreso de efectivo?',
            'r' => 'En [Movimientos manuales](caja-mov), con el concepto que corresponda (los conceptos se cargan en [Conceptos de caja](caja-conceptos)).'],
        ['tema' => 'caja', 'de' => ['caja-mov'], 'p' => '¿Cómo rindo el efectivo a otra caja?',
            'r' => 'En [Movimientos manuales](caja-mov) elegí el concepto de rendición (por ejemplo 7 · Rendición de dinero): pide la caja destino. Podés enviar efectivo, cheques y transferencias: salen de tu caja y entran en la otra en un solo paso, y se emite el comprobante en PDF.'],
        ['tema' => 'caja', 'de' => ['caja-detalle'], 'p' => '¿Dónde veo lo que entró en la caja?',
            'r' => 'En [Detalle de caja](caja-detalle), por número de caja o por fechas, con todos los medios de pago. El Inicio muestra el resumen del día.'],

        // ---------- Cuentas corrientes ----------
        ['tema' => 'cc', 'de' => ['cc-cobro'], 'p' => '¿Cómo cobro una deuda de un cliente?',
            'r' => 'Con [Pagos ctas ctes (recibo)](cc-cobro): elegís el cliente, imputás factura por factura (con interés si corresponde) o dejás un importe a cuenta, y cargás los medios de pago y las retenciones. Necesita la caja abierta.'],
        ['tema' => 'cc', 'de' => ['cc-recibos'], 'p' => 'Me equivoqué en un recibo.',
            'r' => 'Anulalo en [Anular recibo](cc-recibos) y hacelo de nuevo. Anular revierte todo: medios de pago, imputaciones y caja. No deja si ya se cobraron los cupones de tarjeta, si algún cheque salió de la cartera o si la transferencia está conciliada.'],
        ['tema' => 'cc', 'de' => ['cc-aplicar'], 'p' => 'Tengo un pago a cuenta o una nota de crédito sin aplicar.',
            'r' => 'En [Imputar pagos](cc-aplicar): a la izquierda tildás el comprobante a favor y a la derecha las facturas que cancela, en el orden en que las tildás.'],
        ['tema' => 'cc', 'de' => ['cc-inf'], 'p' => '¿Cómo veo el saldo y los movimientos de un cliente?',
            'r' => 'En [Informe de ctas ctes](cc-inf): movimientos con saldo anterior, comprobantes pendientes con atraso e intereses, y el resumen de todos los clientes.'],
        ['tema' => 'cc', 'de' => ['cc-cobro', 'cc-inf'], 'p' => '¿Cómo se calculan los intereses por mora?',
            'r' => 'Solo a los clientes que en su ficha tienen marcado que se les cobra interés: saldo × días de atraso × tasa diaria de Tasas de interés. Se muestran aparte y no suman al saldo de la cuenta corriente.'],
        ['tema' => 'cc', 'de' => [], 'admin' => true, 'p' => 'No aparece Cuenta corriente en el menú.',
            'r' => 'La empresa está en plan **Básico** (sin cuenta corriente). Se cambia en [Parámetros generales](parametros) › Empresa › Plan.'],

        // ---------- Artículos, precios y stock ----------
        ['tema' => 'stock', 'de' => ['listas-costos', 'listas-precios'], 'p' => '¿Cómo actualizo los precios?',
            'r' => "- [Actualizar lista de costos](listas-costos): sube o baja los costos un porcentaje.\n- [Actualizar lista de precios](listas-precios): recalcula los precios de venta de cada lista a partir del costo.\nLas dos muestran una vista previa antes de aplicar."],
        ['tema' => 'stock', 'de' => ['etiquetas', 'articulos-abm', 'kits', 'listas-precios'], 'p' => '¿Cómo imprimo etiquetas de góndola?',
            'r' => "En [Etiquetas](etiquetas) armás una lista acumulando: **rango de artículos** (desde/hasta código), **rango de proveedores** o **un artículo** suelto (buscador). Cada **Agregar a la lista** suma sin borrar lo anterior. En Impresión elegís **código de barras** o **QR** (se recuerda en esta PC). Después ajustás copias e **Imprimir** en A4 (3×8 o 2×7). El precio es el final con IVA, como en Emitir factura.\nSi actualizás precios en [Actualizar lista de precios](listas-precios) (o costos con recalcular listas), al terminar pregunta si querés imprimir las etiquetas de esos artículos y te lleva a Etiquetas con la lista cargada."],
        ['tema' => 'fac', 'de' => ['fac-emitir', 'parametros'], 'p' => '¿Se puede usar balanza con etiqueta?',
            'r' => "Todavía no. Cuando se agregue, la configuración va en [Parámetros generales](parametros) › Empresa (prefijos del código, si trae peso o importe). La balanza pesa e imprime; al escanear la etiqueta en Emitir factura Litoral arma el renglón. Hace falta una etiqueta de muestra del local para definir el formato."],
        ['tema' => 'stock', 'de' => ['stock-ingreso', 'compras-carga'], 'p' => '¿Cómo cargo la mercadería que llegó?',
            'r' => 'Si viene con factura del proveedor, en [Cargar comprobante de proveedor](compras-carga): suma el stock y queda la compra. Para ajustes sin comprobante, [Ingresos manuales](stock-ingreso).'],
        ['tema' => 'stock', 'de' => ['stock-egreso', 'stock-cero', 'stock-control'], 'p' => 'El stock de un artículo no coincide con lo que hay.',
            'r' => 'Para un ajuste puntual usá [Ingresos manuales](stock-ingreso) o [Egresos manuales](stock-egreso). Para una toma completa (góndola / depósito) usá [Control de stock](stock-control): armás la orden en la web, el encargado cuenta en la APK sin ver el teórico, y al autorizar acá se ajustan solo los contados. Lo no contado no se pone en cero. Para ver de dónde viene una diferencia, mirá [Movimientos de stock](stock-inf-mov).'],
        ['tema' => 'stock', 'de' => ['stock-control'], 'p' => '¿Cómo se hace un control de stock / toma de inventario?',
            'r' => "1. En [Control de stock](stock-control) armás la lista como en Etiquetas: **Agregar a la lista** con rango de artículos, de proveedores o uno suelto (se acumula). Después **Crear orden**. Se excluyen kits y artículos con serie.\n2. El encargado abre la APK con la misma sesión y cuenta. Puede ir grabando parciales.\n3. Cuando termina, cierra el conteo desde la app (`final`) o desde la web.\n4. En la web revisás diferencias y tocás **Autorizar**: recién ahí se mueve el stock. Anular no toca stock."],
        ['tema' => 'stock', 'de' => ['articulos-abm', 'stock-series'], 'p' => '¿Cómo activo el número de serie en un artículo?',
            'r' => 'En [Artículos](articulos-abm) marcá **Usa número de serie**: en el alta, o en un artículo existente con Modificar. Si el artículo ya tiene stock, al grabar te pide **una serie por cada unidad en stock** de cada sucursal (si hay 20, las 20): no se puede dejar parte con serie y parte sin. Se pueden pegar o escanear, una por renglón. No se puede en el kit mismo, en servicios ni en artículos que no controlan stock (sí en los componentes de un kit). Para destildarlo el stock tiene que estar en 0, contando las unidades comprometidas en kits armados.'],
        ['tema' => 'stock', 'de' => ['fac-emitir', 'fac-fiscal', 'compras-carga', 'stock-ingreso', 'stock-egreso', 'stock-sucursales'], 'p' => '¿Qué pasa al vender o comprar un artículo con serie?',
            'r' => 'En **Emitir factura** las series se piden al final: cargás todos los artículos (así el cliente sabe el total), traés los equipos del depósito y al tocar **Grabar (F8)** el sistema pide las series de cada renglón que las lleve, una pantalla por artículo; con la lectora escaneás y Enter. Después pasa al cobro. En egresos y movimientos elegís de las que están en stock; en una compra o ingreso cargás las nuevas; en una nota de crédito elegís cuáles devuelve el cliente. No graba si falta alguna. Las series salen impresas debajo del renglón en la factura y el remito (en el ticket fiscal todavía no). Un movimiento manual con series no se modifica: se borra y se carga de nuevo.'],
        ['tema' => 'stock', 'de' => ['stock-series', 'articulos-abm'], 'p' => '¿Cómo sé a quién le vendí una serie?',
            'r' => 'En [Números de serie](stock-series) buscá la serie (o parte): muestra si está en stock y todo su recorrido (compra, venta, devolución) con comprobante, cliente o proveedor y usuario. Para dejar de usar serie en un artículo, su stock tiene que estar en 0; el historial queda.'],
        ['tema' => 'stock', 'de' => ['kits'], 'p' => '¿Cómo funcionan los kits?',
            'r' => 'Un kit se arma con sus componentes en [Kits de artículos](kits). Al armar N kits, los componentes pasan a comprometidos; al vender el kit se descuenta el kit armado. El precio del kit sale de sus componentes menos el descuento del kit. Si un componente usa número de serie, al armar solo se compromete la cantidad: la serie se elige al vender el kit (y en la nota de crédito, cuál vuelve).'],

        // ---------- Compras, bancos e IVA ----------
        ['tema' => 'otros', 'de' => ['ccp-op'], 'p' => '¿Cómo le pago a un proveedor?',
            'r' => 'Con [Órdenes de pago](ccp-op): elegís el proveedor, las facturas que pagás, las retenciones y los medios de pago (efectivo, cheques, transferencia).'],
        ['tema' => 'otros', 'de' => ['bco-che3'], 'p' => '¿Dónde veo los cheques de terceros que tenemos?',
            'r' => 'En [Cartera de cheques de 3ros](bco-che3), con su estado. El listado completo por fechas está en [Informe de cheques de 3ros](bco-che3-inf).'],
        ['tema' => 'otros', 'de' => ['iva-ventas-digital', 'iva-compras-digital'], 'p' => '¿Cómo saco el Libro IVA Digital para ARCA?',
            'r' => 'En [Libro IVA Digital Ventas](iva-ventas-digital) y [Libro IVA Digital Compras](iva-compras-digital): elegís el período y genera los archivos para importar en ARCA.'],

        // ---------- Administración ----------
        ['tema' => 'admin', 'de' => ['usuarios'], 'admin' => true, 'p' => '¿Qué tengo que hacer para que un usuario nuevo pueda facturar?',
            'r' => "1. Darlo de alta en [Usuarios](usuarios) con clave y perfil.\n2. Asignarle una caja en [ABM Cajas](caja-abm).\n3. Si trabajan con vendedores, asignarle el vendedor en su usuario.\n4. Si factura en fiscal, asignarle la impresora en [Impresoras fiscales](fis-config)."],
        ['tema' => 'admin', 'de' => ['diagnostico'], 'admin' => true, 'p' => '¿Cómo sé si está todo bien configurado?',
            'r' => 'Abrí [Diagnóstico](diagnostico): revisa base, backups, ARCA, Mercado Pago, impresoras y la PC desde la que entrás. Cada renglón en rojo tiene el enlace a la pantalla donde se corrige. **Copiar informe** lo deja listo para pegarlo en WhatsApp o en un mail a soporte.'],
        ['tema' => 'admin', 'de' => ['certificado'], 'admin' => true, 'p' => 'Se vence el certificado de ARCA.',
            'r' => 'El Diagnóstico avisa 30 días antes. El contador o la empresa genera uno nuevo en ARCA y se sube en [Certificado y conexión](certificado) con su clave. Sin certificado vigente no se puede emitir factura electrónica.'],
        ['tema' => 'admin', 'de' => ['diagnostico'], 'admin' => true, 'p' => '¿Se hacen backups solos?',
            'r' => 'El sistema no hace backups: hay que dejar programado un backup diario de la base en el servidor (lo configura el técnico) y, mejor, una copia fuera de esa PC. El [Diagnóstico](diagnostico) muestra la fecha del último backup.'],
        ['tema' => 'admin', 'de' => ['parametros'], 'admin' => true, 'p' => '¿Dónde se configura el comportamiento general?',
            'r' => 'En [Parámetros generales](parametros): plan, cierre de caja, códigos automáticos de artículos y clientes, descuentos y bonificaciones permitidos, control de stock, vendedores y comandera.'],
    ];
}

/** Preguntas que ve el usuario actual (las de Administrador solo él). */
function litoral_ayuda_visibles()
{
    $admin = function_exists('litoral_perm_es_admin') && litoral_perm_es_admin();
    return array_values(array_filter(litoral_ayuda_preguntas(), static function ($q) use ($admin) {
        return $admin || empty($q['admin']);
    }));
}

/** ¿Tiene preguntas propias esa pantalla? (para el botón "?" de la barra). */
function litoral_ayuda_hay($itemId)
{
    foreach (litoral_ayuda_visibles() as $q) {
        if (in_array($itemId, $q['de'], true)) {
            return true;
        }
    }
    return false;
}

/** Respuesta a HTML: **negrita**, [texto](item) = enlace si el usuario ve esa pantalla, renglones con "- " o "1. " = listas. */
function litoral_ayuda_html($txt)
{
    $h = coscal_h($txt);
    $h = preg_replace('/\*\*(.+?)\*\*/u', '<strong>$1</strong>', $h);
    $h = preg_replace_callback('/\[([^\]]+)\]\(([a-z0-9\-]+)\)/u', static function ($m) {
        $it = litoral_menu_item($m[2]);
        return $it ? '<a href="dashboardLitoral.php?menu=' . $it['section'] . '&amp;item=' . $m[2] . '">' . $m[1] . '</a>' : '<strong>' . $m[1] . '</strong>';
    }, $h);
    $out = '';
    $lista = '';
    foreach (explode("\n", $h) as $l) {
        if (preg_match('/^(- |\d+\. )(.*)$/u', $l, $m)) {
            $tag = $m[1] === '- ' ? 'ul' : 'ol';
            if ($lista !== $tag) {
                $out .= $lista ? '</' . $lista . '>' : '';
                $out .= '<' . $tag . '>';
                $lista = $tag;
            }
            $out .= '<li>' . $m[2] . '</li>';
            continue;
        }
        if ($lista) {
            $out .= '</' . $lista . '>';
            $lista = '';
        }
        $out .= '<p>' . $l . '</p>';
    }
    return $out . ($lista ? '</' . $lista . '>' : '');
}

/** Base de conocimiento (FAQ visibles) para la pantalla Consulta. */
function litoral_ayuda_kb()
{
    $kb = [];
    foreach (litoral_ayuda_visibles() as $i => $q) {
        $temaNom = LITORAL_AYUDA_TEMAS[$q['tema']] ?? $q['tema'];
        $keys = litoral_tab_str($q['keys'] ?? '');
        $kb[] = [
            'i' => $i,
            'p' => $q['p'],
            'tema' => $temaNom,
            'txt' => mb_strtolower($q['p'] . ' ' . $q['r'] . ' ' . $temaNom . ' ' . $keys),
            'keys' => $keys,
            'html' => litoral_ayuda_html($q['r']),
        ];
    }
    return $kb;
}

function litoral_sim_ayuda($soloConsulta = false)
{
    if ($soloConsulta) {
        litoral_sim_ayuda_consulta();
        return;
    }
    $de = preg_replace('/[^a-z0-9\-]/', '', (string)($_GET['de'] ?? ''));
    $deItem = $de !== '' ? litoral_menu_item($de) : null;
    $qs = litoral_ayuda_visibles();
    $temas = array_values(array_unique(array_column($qs, 'tema')));
    echo '<div class="cli-abm ayuda">';
    echo '<div class="ay-bar"><input type="search" id="ayBuscar" placeholder="Buscar: caja, nota de crédito, QR, impresora…" autocomplete="off">';
    echo '<div class="ay-temas" id="ayTemas"><button type="button" class="ay-tema is-on" data-t="">Todas</button>';
    foreach ($temas as $t) {
        echo '<button type="button" class="ay-tema" data-t="' . $t . '">' . coscal_h(LITORAL_AYUDA_TEMAS[$t] ?? $t) . '</button>';
    }
    echo '</div></div>';
    if ($deItem) {
        echo '<p class="ay-de" id="ayDe">Preguntas de <strong>' . coscal_h($deItem['label']) . '</strong> · <a href="#" id="ayTodas">ver todas</a></p>';
    }
    echo '<div id="ayLista">';
    foreach ($qs as $i => $q) {
        $temaNom = LITORAL_AYUDA_TEMAS[$q['tema']] ?? $q['tema'];
        $keys = litoral_tab_str($q['keys'] ?? '');
        $txt = mb_strtolower($q['p'] . ' ' . $q['r'] . ' ' . $temaNom . ' ' . $keys);
        echo '<details class="ay-q" data-i="' . $i . '" data-t="' . $q['tema'] . '" data-de="' . coscal_h(implode(' ', $q['de'])) . '" data-txt="' . coscal_h($txt) . '">'
            . '<summary>' . coscal_h($q['p']) . '<span class="ay-q-t">' . coscal_h($temaNom) . '</span></summary>'
            . '<div class="ay-r">' . litoral_ayuda_html($q['r']) . '</div></details>';
    }
    echo '</div><p class="ay-vacio" id="ayVacio" hidden>No hay preguntas con esas palabras. Probá con otra o andá a <a href="dashboardLitoral.php?menu=ayuda&amp;item=ayuda-consulta">Consulta</a>.</p>';
    echo '</div>';
    echo '<script>window.LIT_AY_DE = ' . json_encode($deItem ? $de : '', JSON_UNESCAPED_UNICODE) . ';</script>';
    echo <<<'JS'
<script>
(function () {
  var de = window.LIT_AY_DE, tema = '', qs = Array.prototype.slice.call(document.querySelectorAll('.ay-q'));
  function $(id) { return document.getElementById(id); }
  function norm(s) { return String(s || '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, ''); }
  qs.forEach(function (q) { q._txt = norm(q.getAttribute('data-txt')); });
  function filtrar() {
    var pal = norm($('ayBuscar').value).split(/\s+/).filter(Boolean), n = 0;
    qs.forEach(function (q) {
      var ok = (!de || (' ' + q.getAttribute('data-de') + ' ').indexOf(' ' + de + ' ') >= 0)
        && (!tema || q.getAttribute('data-t') === tema)
        && pal.every(function (p) { return q._txt.indexOf(p) >= 0; });
      q.hidden = !ok;
      if (ok) n++;
    });
    $('ayVacio').hidden = n > 0;
    if (de && n === 1) qs.forEach(function (q) { if (!q.hidden) q.open = true; });
  }
  $('ayBuscar').addEventListener('input', filtrar);
  $('ayTemas').addEventListener('click', function (e) {
    var b = e.target.closest('.ay-tema');
    if (!b) return;
    tema = b.getAttribute('data-t');
    document.querySelectorAll('.ay-tema').forEach(function (x) { x.classList.toggle('is-on', x === b); });
    filtrar();
  });
  if ($('ayTodas')) $('ayTodas').addEventListener('click', function (e) { e.preventDefault(); de = ''; $('ayDe').hidden = true; filtrar(); });
  filtrar();
  $('ayBuscar').focus();
})();
</script>
JS;
}

function litoral_sim_ayuda_consulta()
{
    $kb = litoral_ayuda_kb();
    echo '<div class="cli-abm ayuda">';
    echo '<p class="abm-hint">Escribí tu duda en lenguaje natural (configuración, por qué no deja vender, precios, caja…). '
        . 'Responde solo con el conocimiento de Litoral. Si la consulta no es del sistema, te lo dice. '
        . 'El listado completo está en <a href="dashboardLitoral.php?menu=ayuda&amp;item=ayuda">Preguntas frecuentes</a>.</p>';
    echo '<div class="ay-ask">';
    echo '<textarea id="ayAsk" rows="3" maxlength="400" placeholder="Ej.: Puse el precio en el artículo pero me dice que defina la lista de precios"></textarea>';
    echo '<button type="button" class="btn" id="ayAskBtn">Consultar</button>';
    echo '</div>';
    echo '<div id="ayAskOut" class="ay-ask-out" hidden></div>';
    echo '</div>';
    echo '<script>window.LIT_AY_KB = ' . json_encode($kb, JSON_UNESCAPED_UNICODE) . ';</script>';
    echo <<<'JS'
<script>
(function () {
  var KB = window.LIT_AY_KB || [];
  function $(id) { return document.getElementById(id); }
  function norm(s) { return String(s || '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, ''); }
  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c];
    });
  }
  var STOP = { el:1, la:1, los:1, las:1, un:1, una:1, de:1, del:1, al:1, a:1, en:1, y:1, o:1, que:1, por:1, para:1, con:1, mi:1, me:1, se:1, es:1, no:1, si:1, lo:1, su:1, sus:1, the:1, como:1, esta:1, este:1, eso:1, hay:1, muy:1, ya:1, le:1, les:1 };
  var SIN = {
    vender: ['venta', 'facturar', 'factura', 'emitir', 'cobrar'],
    precio: ['precios', 'lista', 'listas', 'costo', 'margen'],
    lista: ['listas', 'precios', 'actualizar'],
    articulo: ['articulos', 'producto', 'mercaderia', 'item'],
    stock: ['existencia', 'inventario', 'deposito'],
    caja: ['cajas', 'turno', 'apertura', 'cierre'],
    descuento: ['bonificacion', 'dto', 'bonif', 'rebaja'],
    tarjeta: ['cuotas', 'cupon', 'interes', 'plan'],
    serie: ['series', 'numero de serie', 'trazabilidad'],
    arca: ['afip', 'cae', 'electronica', 'homologacion'],
    impresora: ['fiscal', 'ticket', 'epson', 'hasar'],
    transferencia: ['qr', 'mercado pago', 'mp'],
    cliente: ['cuit', 'cuenta corriente', 'ctacte'],
    proveedor: ['compra', 'compras', 'op'],
    usuario: ['perfil', 'permiso', 'clave', 'login']
  };
  function tokens(s) {
    return norm(s).replace(/[^a-z0-9ñ\s]/g, ' ').split(/\s+/).filter(function (w) {
      return w.length > 1 && !STOP[w];
    });
  }
  function expand(ws) {
    var out = {}, i, w, syn, j;
    for (i = 0; i < ws.length; i++) {
      w = ws[i];
      out[w] = 1;
      syn = SIN[w];
      if (syn) for (j = 0; j < syn.length; j++) out[norm(syn[j])] = 1;
      for (var k in SIN) {
        if (SIN[k].indexOf(w) >= 0) {
          out[k] = 1;
          SIN[k].forEach(function (x) { out[norm(x)] = 1; });
        }
      }
    }
    return Object.keys(out);
  }
  function score(q, words) {
    var t = norm(q.txt), p = norm(q.p), keys = norm(q.keys || ''), sc = 0, hit = 0, i, w;
    for (i = 0; i < words.length; i++) {
      w = words[i];
      if (p.indexOf(w) >= 0) { sc += 4; hit++; }
      else if (keys.indexOf(w) >= 0) { sc += 3; hit++; }
      else if (t.indexOf(w) >= 0) { sc += 1; hit++; }
    }
    if (hit < 1) return 0;
    if (words.length >= 3 && hit < 2) return 0;
    return sc + hit;
  }
  function consultar() {
    var raw = String($('ayAsk').value || '').trim();
    var out = $('ayAskOut');
    if (raw.length < 6) {
      out.hidden = false;
      out.innerHTML = '<p class="ay-ask-no">Escribí un poco más la consulta (qué te pasa o qué mensaje ves).</p>';
      return;
    }
    var words = expand(tokens(raw));
    if (!words.length) {
      out.hidden = false;
      out.innerHTML = '<p class="ay-ask-no">No pude interpretar la consulta. Probá con otras palabras de Litoral (factura, precio, caja, stock…).</p>';
      return;
    }
    var ranked = KB.map(function (q) {
      return { q: q, s: score(q, words) };
    }).filter(function (x) { return x.s > 0; })
      .sort(function (a, b) { return b.s - a.s || a.q.p.length - b.q.p.length; });
    var min = Math.max(5, Math.min(10, words.length * 2));
    var top = ranked.filter(function (x) { return x.s >= min; }).slice(0, 3);
    if (!top.length && ranked.length && ranked[0].s >= 4) top = ranked.slice(0, 1);
    if (!top.length) {
      out.hidden = false;
      out.innerHTML = '<p class="ay-ask-no"><strong>No tengo esa consulta en Litoral.</strong> '
        + 'Solo respondo dudas de configuración y uso del sistema. Si es otra cosa, no corresponde acá: consultá al Administrador o a soporte.</p>';
      return;
    }
    out.hidden = false;
    out.innerHTML = '<p class="ay-ask-ok">Según la ayuda de Litoral:</p>' + top.map(function (x) {
      return '<article class="ay-ask-hit"><h3>' + esc(x.q.p) + ' <span class="ay-q-t">' + esc(x.q.tema)
        + '</span></h3><div class="ay-r">' + x.q.html + '</div>'
        + '<a class="btn secondary ay-ask-goto" href="dashboardLitoral.php?menu=ayuda&amp;item=ayuda">Ver preguntas frecuentes</a></article>';
    }).join('');
  }
  $('ayAskBtn').addEventListener('click', consultar);
  $('ayAsk').addEventListener('keydown', function (e) {
    if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); consultar(); }
  });
  $('ayAsk').focus();
})();
</script>
JS;
}
