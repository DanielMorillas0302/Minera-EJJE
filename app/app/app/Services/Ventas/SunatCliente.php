<?php

namespace App\Services\Ventas;

use App\Models\Ventas\ComprobanteVenta;
use App\Models\Ventas\ResumenDiario;
use DateTime;
use DateTimeZone;
use Greenter\Model\Client\Client;
use Greenter\Model\Company\Address;
use Greenter\Model\Company\Company;
use Greenter\Model\Sale\FormaPagos\FormaPagoContado;
use Greenter\Model\Sale\Invoice;
use Greenter\Model\Sale\Legend;
use Greenter\Model\Sale\Note;
use Greenter\Model\Sale\SaleDetail;
use Greenter\Model\Summary\Summary;
use Greenter\Model\Summary\SummaryDetail;
use Greenter\See;
use Greenter\Ws\Services\SunatEndpoints;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * Adaptador de Greenter (thegreenter/greenter) para SUNAT.
 *
 * - Construye los modelos Greenter (Invoice, SaleDetail, Summary…) a partir de nuestros comprobantes.
 * - Modo BETA: envía a SunatEndpoints::FE_BETA con las credenciales de prueba (RUC 20000000001 / MODDATOS).
 * - Modo SIMULADO: firma el XML con Greenter pero no lo envía; devuelve un CDR simulado "aceptado".
 *   Si Greenter aún no está instalado (composer require greenter/lite), genera un XML UBL de referencia
 *   sin firma para que el flujo pueda demostrarse igual.
 */
class SunatCliente
{
    public function modo(): string
    {
        return in_array(config('sunat.modo'), ['BETA', 'SIMULADO'], true) ? config('sunat.modo') : 'SIMULADO';
    }

    public function greenterInstalado(): bool
    {
        return class_exists(See::class);
    }

    // ─────────────────────────── Comprobantes ───────────────────────────

    /**
     * @return array{exito: bool, codigo: ?string, descripcion: ?string, notas: list<string>, xml: ?string, cdr_zip: ?string, hash: ?string}
     */
    public function enviarComprobante(ComprobanteVenta $comprobante): array
    {
        $comprobante->loadMissing(['cliente', 'detalles', 'comprobanteReferencia']);

        if (! $this->greenterInstalado()) {
            if ($this->modo() === 'BETA') {
                throw new RuntimeException('Greenter no está instalado. Ejecute `composer require greenter/lite` para enviar al ambiente BETA de SUNAT.');
            }
            $xml = $this->xmlReferencia($comprobante);

            return $this->resultadoSimulado($comprobante->numero_completo, $xml, hash('sha1', $xml), 'XML de referencia sin firma (Greenter no instalado)');
        }

        $documento = $this->construirDocumento($comprobante);
        $see = $this->see();

        if ($this->modo() === 'SIMULADO') {
            $xml = $see->getXmlSigned($documento);

            return $this->resultadoSimulado($comprobante->numero_completo, $xml, $this->extraerHash($xml));
        }

        $resultado = $see->send($documento);
        $xml = $see->getFactory()->getLastXml();

        if (! $resultado->isSuccess()) {
            $error = $resultado->getError();

            return [
                'exito' => false,
                'codigo' => (string) $error?->getCode(),
                'descripcion' => (string) $error?->getMessage(),
                'notas' => [],
                'xml' => $xml,
                'cdr_zip' => null,
                'hash' => $xml ? $this->extraerHash($xml) : null,
            ];
        }

        $cdr = $resultado->getCdrResponse();

        return [
            'exito' => true,
            'codigo' => (string) $cdr->getCode(),
            'descripcion' => (string) $cdr->getDescription(),
            'notas' => array_values((array) $cdr->getNotes()),
            'xml' => $xml,
            'cdr_zip' => $resultado->getCdrZip(),
            'hash' => $this->extraerHash($xml),
        ];
    }

    // ─────────────────────────── Resumen diario ───────────────────────────

    /**
     * @param  Collection<int, ComprobanteVenta>  $boletas
     * @return array{exito: bool, ticket: ?string, codigo: ?string, descripcion: ?string, xml: ?string}
     */
    public function enviarResumen(ResumenDiario $resumen, Collection $boletas): array
    {
        if (! $this->greenterInstalado()) {
            if ($this->modo() === 'BETA') {
                throw new RuntimeException('Greenter no está instalado. Ejecute `composer require greenter/lite`.');
            }

            return [
                'exito' => true,
                'ticket' => 'SIM-'.now()->format('YmdHis').'-'.$resumen->correlativo,
                'codigo' => null,
                'descripcion' => 'Resumen diario simulado (Greenter no instalado)',
                'xml' => $this->xmlResumenReferencia($resumen, $boletas),
            ];
        }

        $summary = $this->construirResumen($resumen, $boletas);
        $see = $this->see();

        if ($this->modo() === 'SIMULADO') {
            return [
                'exito' => true,
                'ticket' => 'SIM-'.now()->format('YmdHis').'-'.$resumen->correlativo,
                'codigo' => null,
                'descripcion' => 'Resumen diario firmado (SIMULADO, no enviado a SUNAT)',
                'xml' => $see->getXmlSigned($summary),
            ];
        }

        $resultado = $see->send($summary);
        $xml = $see->getFactory()->getLastXml();

        if (! $resultado->isSuccess()) {
            return [
                'exito' => false,
                'ticket' => null,
                'codigo' => (string) $resultado->getError()?->getCode(),
                'descripcion' => (string) $resultado->getError()?->getMessage(),
                'xml' => $xml,
            ];
        }

        return [
            'exito' => true,
            'ticket' => $resultado->getTicket(),
            'codigo' => null,
            'descripcion' => 'Resumen recibido por SUNAT; pendiente de consulta del ticket.',
            'xml' => $xml,
        ];
    }

    /**
     * @return array{exito: bool, procesado: bool, codigo: ?string, descripcion: ?string, cdr_zip: ?string}
     */
    public function consultarTicket(string $ticket): array
    {
        if (str_starts_with($ticket, 'SIM-') || ! $this->greenterInstalado() || $this->modo() === 'SIMULADO') {
            return [
                'exito' => true,
                'procesado' => true,
                'codigo' => '0',
                'descripcion' => "El resumen con ticket {$ticket} ha sido aceptado (SIMULADO).",
                'cdr_zip' => null,
            ];
        }

        $resultado = $this->see()->getStatus($ticket);

        if (! $resultado->isSuccess()) {
            $codigo = (string) $resultado->getError()?->getCode();

            return [
                'exito' => false,
                // Solo un código numérico de SUNAT es respuesta final. 98 = en proceso; los errores de red
                // (p. ej. "HTTP: Error Fetching http headers") no son un rechazo: se vuelve a consultar más tarde.
                'procesado' => ctype_digit($codigo) && $codigo !== '98',
                'codigo' => $codigo,
                'descripcion' => (string) $resultado->getError()?->getMessage(),
                'cdr_zip' => null,
            ];
        }

        $cdr = $resultado->getCdrResponse();

        return [
            'exito' => true,
            'procesado' => true,
            'codigo' => (string) $cdr->getCode(),
            'descripcion' => (string) $cdr->getDescription(),
            'cdr_zip' => $resultado->getCdrZip(),
        ];
    }

    // ─────────────────────────── Greenter ───────────────────────────

    /**
     * @return See
     */
    private function see(): object
    {
        $ruta = (string) config('sunat.certificado');
        if (! is_file($ruta)) {
            throw new RuntimeException("No se encontró el certificado digital de prueba en {$ruta}.");
        }

        // Contingencia: si SUNAT no responde, se corta a los pocos segundos y el comprobante queda pendiente
        // (el SoapClient usa default_socket_timeout; por defecto PHP espera 60 s por intento).
        ini_set('default_socket_timeout', (string) max(5, (int) config('sunat.timeout', 20)));

        $see = new See;
        $see->setCertificate((string) file_get_contents($ruta));
        $see->setService(SunatEndpoints::FE_BETA);
        $see->setClaveSOL((string) config('sunat.ruc'), (string) config('sunat.usuario_sol'), (string) config('sunat.clave_sol'));

        return $see;
    }

    /**
     * @return Company
     */
    private function empresa(): object
    {
        $e = config('sunat.emisor');

        $direccion = (new Address)
            ->setUbigueo($e['ubigeo'])
            ->setDepartamento($e['departamento'])
            ->setProvincia($e['provincia'])
            ->setDistrito($e['distrito'])
            ->setUrbanizacion('-')
            ->setDireccion($e['direccion'])
            ->setCodLocal('0000');

        return (new Company)
            ->setRuc((string) config('sunat.ruc'))
            ->setRazonSocial($e['razon_social'])
            ->setNombreComercial($e['nombre_comercial'])
            ->setAddress($direccion);
    }

    private function fechaLima(\DateTimeInterface $fecha): DateTime
    {
        return new DateTime($fecha->format('Y-m-d H:i:s'), new DateTimeZone('America/Lima'));
    }

    /**
     * @return Invoice|Note
     */
    private function construirDocumento(ComprobanteVenta $c): object
    {
        $cliente = (new Client)
            ->setTipoDoc($c->cliente->tipo_documento === '0' ? '0' : $c->cliente->tipo_documento)
            ->setNumDoc($c->cliente->tipo_documento === '0' ? '00000000' : $c->cliente->numero_documento)
            ->setRznSocial($c->cliente->razon_social);

        $detalles = $c->detalles->map(fn ($d) => (new SaleDetail)
            ->setCodProducto($d->codigo ?: 'SRV')
            ->setUnidad($d->unidad_sunat)
            ->setCantidad((float) $d->cantidad)
            ->setMtoValorUnitario((float) $d->valor_unitario)
            ->setDescripcion($d->descripcion)
            ->setMtoBaseIgv((float) $d->valor_venta)
            ->setPorcentajeIgv(18.00)
            ->setIgv((float) $d->igv)
            ->setTipAfeIgv($d->tipo_afectacion_igv)
            ->setTotalImpuestos((float) $d->igv)
            ->setMtoValorVenta((float) $d->valor_venta)
            ->setMtoPrecioUnitario((float) $d->precio_unitario))->all();

        $leyenda = (new Legend)
            ->setCode('1000')
            ->setValue((string) $c->total_letras);

        if ($c->tipo_comprobante === '07') {
            $ref = $c->comprobanteReferencia;

            return (new Note)
                ->setUblVersion('2.1')
                ->setTipoDoc('07')
                ->setSerie($c->serie)
                ->setCorrelativo(str_pad((string) $c->correlativo, 8, '0', STR_PAD_LEFT)) // igual que numero_completo (F001-00000001)
                ->setFechaEmision($this->fechaLima($c->fecha_emision))
                ->setTipDocAfectado($ref?->tipo_comprobante ?? '01')
                ->setNumDocfectado($ref?->numero_completo ?? '')
                ->setCodMotivo($c->codigo_motivo_nota ?: '01')
                ->setDesMotivo($c->motivo_nota ?: 'Anulación de la operación')
                ->setTipoMoneda($c->moneda)
                ->setCompany($this->empresa())
                ->setClient($cliente)
                ->setMtoOperGravadas((float) $c->op_gravada)
                ->setMtoIGV((float) $c->igv)
                ->setTotalImpuestos((float) $c->igv)
                ->setMtoImpVenta((float) $c->total)
                ->setDetails($detalles)
                ->setLegends([$leyenda]);
        }

        return (new Invoice)
            ->setUblVersion('2.1')
            ->setTipoOperacion('0101')
            ->setTipoDoc($c->tipo_comprobante)
            ->setSerie($c->serie)
            ->setCorrelativo(str_pad((string) $c->correlativo, 8, '0', STR_PAD_LEFT)) // igual que numero_completo (F001-00000001)
            ->setFechaEmision($this->fechaLima($c->fecha_emision))
            ->setFormaPago(new FormaPagoContado)
            ->setTipoMoneda($c->moneda)
            ->setCompany($this->empresa())
            ->setClient($cliente)
            ->setMtoOperGravadas((float) $c->op_gravada)
            ->setMtoIGV((float) $c->igv)
            ->setTotalImpuestos((float) $c->igv)
            ->setValorVenta((float) $c->op_gravada)
            ->setSubTotal((float) $c->total)
            ->setMtoImpVenta((float) $c->total)
            ->setDetails($detalles)
            ->setLegends([$leyenda]);
    }

    /**
     * @param  Collection<int, ComprobanteVenta>  $boletas
     * @return Summary
     */
    private function construirResumen(ResumenDiario $resumen, Collection $boletas): object
    {
        $detalles = $boletas->map(fn (ComprobanteVenta $b) => (new SummaryDetail)
            ->setTipoDoc($b->tipo_comprobante)
            ->setSerieNro($b->numero_completo)
            ->setEstado('1') // 1 = adicionar
            ->setClienteTipo($b->cliente?->tipo_documento ?: '1')
            ->setClienteNro($b->cliente?->tipo_documento === '0' ? '00000000' : ($b->cliente?->numero_documento ?? '00000000'))
            ->setTotal((float) $b->total)
            ->setMtoOperGravadas((float) $b->op_gravada)
            // SUNAT exige la tasa del IGV en cada línea del resumen (error 2992 en BETA si falta).
            ->setPorcentajeIgv(round((float) config('contabilidad.igv_tasa', 0.18) * 100, 2))
            ->setMtoIGV((float) $b->igv))->all();

        return (new Summary)
            ->setFecGeneracion($this->fechaLima($resumen->fecha_referencia))
            ->setFecResumen($this->fechaLima($resumen->fecha_generacion))
            ->setCorrelativo(str_pad((string) $resumen->correlativo, 3, '0', STR_PAD_LEFT))
            ->setCompany($this->empresa())
            ->setDetails($detalles);
    }

    // ─────────────────────────── Utilidades ───────────────────────────

    private function extraerHash(string $xml): ?string
    {
        return preg_match('/<ds:DigestValue>([^<]+)<\/ds:DigestValue>/', $xml, $m) ? $m[1] : null;
    }

    /**
     * @return array{exito: bool, codigo: string, descripcion: string, notas: list<string>, xml: string, cdr_zip: null, hash: ?string}
     */
    private function resultadoSimulado(string $numero, string $xml, ?string $hash, ?string $nota = null): array
    {
        return [
            'exito' => true,
            'codigo' => '0',
            'descripcion' => "El comprobante {$numero} ha sido aceptado (SIMULADO – no enviado a SUNAT).",
            'notas' => $nota ? [$nota] : [],
            'xml' => $xml,
            'cdr_zip' => null,
            'hash' => $hash,
        ];
    }

    /**
     * XML UBL 2.1 simplificado (sin firma) usado solo si Greenter no está instalado.
     */
    private function xmlReferencia(ComprobanteVenta $c): string
    {
        $raiz = $c->tipo_comprobante === '07' ? 'CreditNote' : 'Invoice';
        $lineas = $c->detalles->map(fn ($d, $i) => sprintf(
            '<cac:%sLine><cbc:ID>%d</cbc:ID><cbc:%sQuantity unitCode="%s">%s</cbc:%sQuantity><cbc:LineExtensionAmount currencyID="%s">%.2f</cbc:LineExtensionAmount><cac:Item><cbc:Description>%s</cbc:Description></cac:Item></cac:%sLine>',
            $raiz, $i + 1, $raiz === 'Invoice' ? 'Invoiced' : 'Credited', $d->unidad_sunat, $d->cantidad, $raiz === 'Invoice' ? 'Invoiced' : 'Credited', $c->moneda, $d->valor_venta, htmlspecialchars($d->descripcion), $raiz
        ))->implode('');

        return '<?xml version="1.0" encoding="UTF-8"?>'
            .'<!-- XML de referencia generado sin Greenter (no firmado) -->'
            ."<{$raiz} xmlns=\"urn:oasis:names:specification:ubl:schema:xsd:{$raiz}-2\" xmlns:cac=\"urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2\" xmlns:cbc=\"urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2\">"
            .'<cbc:UBLVersionID>2.1</cbc:UBLVersionID>'
            ."<cbc:ID>{$c->numero_completo}</cbc:ID>"
            .'<cbc:IssueDate>'.$c->fecha_emision->format('Y-m-d').'</cbc:IssueDate>'
            ."<cbc:DocumentCurrencyCode>{$c->moneda}</cbc:DocumentCurrencyCode>"
            .($raiz === 'CreditNote'
                ? sprintf(
                    '<cac:DiscrepancyResponse><cbc:ReferenceID>%1$s</cbc:ReferenceID><cbc:ResponseCode>%2$s</cbc:ResponseCode><cbc:Description>%3$s</cbc:Description></cac:DiscrepancyResponse>'
                    .'<cac:BillingReference><cac:InvoiceDocumentReference><cbc:ID>%1$s</cbc:ID><cbc:DocumentTypeCode>%4$s</cbc:DocumentTypeCode></cac:InvoiceDocumentReference></cac:BillingReference>',
                    $c->comprobanteReferencia?->numero_completo ?? '',
                    $c->codigo_motivo_nota ?: '01',
                    htmlspecialchars((string) $c->motivo_nota),
                    $c->comprobanteReferencia?->tipo_comprobante ?? '01',
                )
                : '')
            .sprintf('<cac:TaxTotal><cbc:TaxAmount currencyID="%s">%.2f</cbc:TaxAmount></cac:TaxTotal>', $c->moneda, $c->igv)
            .sprintf('<cac:LegalMonetaryTotal><cbc:LineExtensionAmount currencyID="%1$s">%2$.2f</cbc:LineExtensionAmount><cbc:PayableAmount currencyID="%1$s">%3$.2f</cbc:PayableAmount></cac:LegalMonetaryTotal>', $c->moneda, $c->op_gravada, $c->total)
            .$lineas
            ."</{$raiz}>";
    }

    /**
     * @param  Collection<int, ComprobanteVenta>  $boletas
     */
    private function xmlResumenReferencia(ResumenDiario $resumen, Collection $boletas): string
    {
        $lineas = $boletas->map(fn ($b) => "<Linea documento=\"{$b->numero_completo}\" total=\"{$b->total}\"/>")->implode('');

        return '<?xml version="1.0" encoding="UTF-8"?><!-- Resumen diario de referencia (sin Greenter) -->'
            ."<SummaryDocuments><ID>{$resumen->identificador}</ID>{$lineas}</SummaryDocuments>";
    }
}
