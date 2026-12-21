<?php

if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Tabla de medios de pago del panel: una fila por medio de la cuenta de Khipu, con
 * activo, nombre y descripción del checkout y modo (Embebido o Redirección).
 *
 * Lógica pura (sin WordPress ni WooCommerce): validar la tabla guardada, armarla desde
 * los ajustes de 4.3.x, fusionarla con la lista de medios de la cuenta y aplicarle lo que
 * el comercio editó en el panel. Las reglas siguen al módulo de Magento 2.8.x, salvo que
 * un medio que desaparece de la cuenta conserva su fila.
 *
 * Forma guardada (clave `methods_table` de la opción compartida):
 *   array(
 *     'receiver_id' => cobrador con que se armó la tabla,
 *     'fetched_at'  => fecha ISO 8601 (UTC) de la lista de medios usada,
 *     'methods'     => array(
 *       array('id' => 'SIMPLIFIED_TRANSFER', 'active' => true, 'title' => '...', 'description' => '...',
 *             'mode' => 'embedded'|'redirect', 'new' => true (opcional), 'missing' => true (opcional)),
 *       ...
 *     ),
 *   )
 * `new`: Khipu habilitó el medio después de la primera conexión y el comercio no ha guardado
 * el panel desde entonces. `missing`: la cuenta ya no informa el medio. Ninguna de las dos
 * marcas se guarda en false: se quita la clave.
 */
class WC_Khipu_Methods_Table
{
    const MODE_EMBEDDED = 'embedded';
    const MODE_REDIRECT = 'redirect';

    /** Largo máximo del nombre que se escribe en el panel. */
    const TITLE_MAX_CHARS = 60;

    /** Nombre por defecto de una fila: «Khipu - {medio}». */
    const DEFAULT_TITLE_PREFIX = 'Khipu - ';

    /**
     * Nombres por defecto de versiones anteriores, por medio. Una fila guardada con uno de
     * ellos pasa al nombre por defecto de hoy; un nombre que el comercio escribió no cambia.
     */
    const FORMER_DEFAULT_TITLES = array(
        'REGULAR_TRANSFER' => array('Khipu - Transferencia normal'),
    );

    /** Descripción con que parte una fila nueva (la que traía el panel hasta 4.3.3). */
    const DEFAULT_DESCRIPTION = 'Paga con tu banco';

    /**
     * Nombre por defecto de la fila de un medio.
     *
     * @param string $method_id
     * @return string
     */
    public static function default_title($method_id)
    {
        return self::DEFAULT_TITLE_PREFIX . WC_Khipu_Methods::label($method_id);
    }

    /**
     * Si el medio se puede pagar en Embebido (Khipu Web). El resto siempre redirige.
     *
     * @param mixed $method_id
     * @return bool
     */
    public static function admits_embedded($method_id)
    {
        return WC_Khipu_Methods::opens_in_khipu_web($method_id);
    }

    /**
     * Si la tabla guardada sirve para este cobrador. Una tabla de otro cobrador (se cambió el
     * Id de cobrador) o con otra forma no vale.
     *
     * @param mixed $table
     * @param mixed $receiver_id
     * @return bool
     */
    public static function is_valid($table, $receiver_id)
    {
        $receiver_id = trim((string) $receiver_id);
        return '' !== $receiver_id && is_array($table)
            && isset($table['receiver_id'], $table['methods']) && is_array($table['methods'])
            && trim((string) $table['receiver_id']) === $receiver_id;
    }

    /**
     * La tabla con cada fila bien formada y en el orden de visualización. Se quitan las filas
     * sin id, repetidas o de medios que nunca se ofrecen (DIRECT_DEBIT). Un modo inválido, o
     * Embebido en un medio que no lo admite, queda en Redirección; un nombre vacío vuelve al
     * nombre por defecto.
     *
     * @param array $table tabla válida (ver is_valid())
     * @return array
     */
    public static function normalize(array $table)
    {
        $rows = array();
        foreach ($table['methods'] as $row) {
            if (!is_array($row) || !isset($row['id']) || !is_scalar($row['id'])) {
                continue;
            }
            $id = (string) $row['id'];
            if ('' === $id || isset($rows[$id]) || WC_Khipu_Methods::is_excluded($id)) {
                continue;
            }
            $rows[$id] = self::clean_row($row, $id);
        }
        return array(
            'receiver_id' => trim((string) $table['receiver_id']),
            'fetched_at' => isset($table['fetched_at']) && is_string($table['fetched_at']) ? $table['fetched_at'] : '',
            'methods' => self::ordered($rows),
        );
    }

    /**
     * Fila de un medio, o null si la tabla no la tiene.
     *
     * @param array|null $table tabla normalizada
     * @param string     $method_id
     * @return array|null
     */
    public static function find_row($table, $method_id)
    {
        if (!is_array($table) || empty($table['methods'])) {
            return null;
        }
        foreach ($table['methods'] as $row) {
            if ($row['id'] === $method_id) {
                return $row;
            }
        }
        return null;
    }

    /**
     * Si alguna fila tiene la marca «Nuevo, sin habilitar».
     *
     * @param array|null $table
     * @return bool
     */
    public static function has_new($table)
    {
        if (!is_array($table) || empty($table['methods'])) {
            return false;
        }
        foreach ($table['methods'] as $row) {
            if (!empty($row['new'])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Tabla de una tienda que actualiza desde 4.3.x: la arma con lo que ya tenía, para que el
     * checkout siga igual. Activo = el medio estaba en «Medios de pago a mostrar» y revisado
     * (4.3.2); uno que hoy sale «Nuevo» queda inactivo y marcado. El nombre es el título que se
     * veía («{Título} - {Medio}»), la descripción la de hoy, y el modo el «Modo de pago» global
     * en los medios que admiten Embebido.
     *
     * @param mixed    $receiver_id
     * @param string[] $account_ids   medios de la cuenta (WC_Khipu_Methods::account_method_ids())
     * @param string[] $supported_ids medios que tienen pasarela en este plugin
     * @param array    $legacy        ajustes de 4.3.x: title, description, embedded, enabled_methods (cada uno opcional)
     * @param mixed    $reviewed      registro de medios revisados (WC_Khipu_Methods::is_reviewed())
     * @param string   $now           fecha ISO 8601
     * @return array
     */
    public static function from_legacy($receiver_id, array $account_ids, array $supported_ids, array $legacy, $reviewed, $now)
    {
        $title = isset($legacy['title']) ? $legacy['title'] : null;
        $description = isset($legacy['description']) && is_string($legacy['description']) ? $legacy['description'] : self::DEFAULT_DESCRIPTION;
        $embedded = !(isset($legacy['embedded']) && 'no' === $legacy['embedded']);
        $selection = isset($legacy['enabled_methods']) ? $legacy['enabled_methods'] : '';
        $rows = array();
        foreach (self::clean_ids($account_ids) as $id) {
            $supported = in_array($id, $supported_ids, true);
            $reviewed_ok = WC_Khipu_Methods::is_reviewed($id, $reviewed, $receiver_id);
            $row = array(
                'id' => $id,
                'active' => $supported && $reviewed_ok && WC_Khipu_Methods::is_selected($id, $selection),
                'title' => WC_Khipu_Methods::compose_title($title, $id),
                'description' => $description,
                'mode' => ($embedded && self::admits_embedded($id)) ? self::MODE_EMBEDDED : self::MODE_REDIRECT,
            );
            if ($supported && !$reviewed_ok) {
                $row['new'] = true;
            }
            $rows[$id] = $row;
        }
        return self::wrap($receiver_id, $rows, $now);
    }

    /**
     * Fusiona la lista de medios de la cuenta con la tabla guardada (al guardar el panel
     * o dibujarlo).
     *
     * - Sin tabla de este cobrador (primera conexión o cambio de Id de cobrador): cada medio entra
     *   activo, sin marca, con su nombre por defecto.
     * - Con tabla: una fila que ya existía conserva activo, nombre, descripción y modo. Un medio
     *   nuevo entra inactivo y con la marca «Nuevo, sin habilitar». Una fila cuyo medio ya no está
     *   en la cuenta se conserva con la marca `missing` (se aparta de Magento, que la borra); si el
     *   medio vuelve, recupera su fila tal como estaba.
     * - Un medio sin pasarela en este plugin entra siempre inactivo y sin marca: se ve en el panel,
     *   pero no se puede ofrecer.
     * - Modo inicial: Embebido en los medios que lo admiten, salvo la simplificada cuando el «Modo
     *   de pago» de 4.3.x quedó en Redirección. El resto siempre Redirección.
     *
     * @param mixed    $saved          tabla guardada (cualquier valor)
     * @param mixed    $receiver_id
     * @param string[] $account_ids
     * @param string[] $supported_ids
     * @param mixed    $legacy_embedded «Modo de pago» de 4.3.x ('yes', 'no' o null)
     * @param string   $now
     * @return array
     */
    public static function merge($saved, $receiver_id, array $account_ids, array $supported_ids, $legacy_embedded, $now)
    {
        $first = !self::is_valid($saved, $receiver_id);
        $previous = array();
        if (!$first) {
            foreach (self::normalize($saved)['methods'] as $row) {
                $previous[$row['id']] = $row;
            }
        }
        $rows = array();
        foreach (self::clean_ids($account_ids) as $id) {
            $supported = in_array($id, $supported_ids, true);
            if (isset($previous[$id])) {
                $row = $previous[$id];
                unset($row['missing'], $previous[$id]);
            } else {
                $row = array(
                    'id' => $id,
                    'active' => $first && $supported,
                    'title' => self::default_title($id),
                    'description' => self::DEFAULT_DESCRIPTION,
                    'mode' => self::initial_mode($id, $legacy_embedded),
                );
                if (!$first && $supported) {
                    $row['new'] = true;
                }
            }
            if (!$supported) {
                $row['active'] = false;
                unset($row['new']);
            }
            $rows[$id] = $row;
        }
        foreach ($previous as $id => $row) {
            $row['missing'] = true;
            $rows[$id] = $row;
        }
        return self::wrap($receiver_id, $rows, $now);
    }

    /**
     * Aplica lo que el comercio editó en el panel. La estructura sale de la tabla: un id que no
     * está en ella se ignora y nunca se crean filas. Por cada fila que viene en el POST:
     * - activo solo si llega '1'; un medio sin pasarela queda inactivo y no se edita;
     * - se quita la marca «Nuevo, sin habilitar», se active o no;
     * - el nombre se recorta y, si queda vacío o no llega, se conserva el guardado. Uno nuevo de
     *   más de TITLE_MAX_CHARS se corta; el guardado se acepta tal cual aunque sea más largo
     *   (la migración copia el título de 4.3.x sin recortarlo), también cuando el navegador lo
     *   devuelve con otra forma (entidades HTML, etiquetas, espacios), y uno editado puede
     *   llegar hasta el largo del guardado;
     * - la descripción se recorta; si no llega se conserva (vacía sí se guarda vacía);
     * - el modo se toma si es válido y el medio admite Embebido; si no llega o es inválido se
     *   conserva el guardado; un medio que no admite Embebido queda en Redirección.
     * Una fila apagada en el panel llega sin nombre, descripción ni modo (campos bloqueados):
     * conserva los suyos.
     *
     * @param array    $table         tabla normalizada
     * @param mixed    $posted        array(id => array('active', 'title', 'description', 'mode')), ya saneado
     * @param string[] $supported_ids
     * @return array
     */
    public static function apply_edits(array $table, $posted, array $supported_ids)
    {
        if (!is_array($posted)) {
            return $table;
        }
        foreach ($table['methods'] as $i => $row) {
            $id = $row['id'];
            if (!isset($posted[$id]) || !is_array($posted[$id])) {
                continue;
            }
            $edit = $posted[$id];
            unset($row['new']);
            if (!in_array($id, $supported_ids, true)) {
                // Medio sin pasarela: no se puede activar ni editar.
                $row['active'] = false;
                $table['methods'][$i] = $row;
                continue;
            }
            $row['active'] = isset($edit['active']) && '1' === (string) $edit['active'];
            if (isset($edit['title']) && is_string($edit['title'])) {
                $title = trim($edit['title']);
                if ('' !== $title && $title !== $row['title'] && $title !== self::as_posted($row['title'])) {
                    // Un nombre guardado más largo que el tope (migrado de 4.3.x) no obliga a
                    // acortarlo al corregirlo: el tope es el mayor entre ambos.
                    $row['title'] = self::cut($title, max(self::TITLE_MAX_CHARS, self::length($row['title'])));
                }
            }
            if (isset($edit['description']) && is_string($edit['description'])) {
                $row['description'] = trim($edit['description']);
            }
            if (!self::admits_embedded($id)) {
                $row['mode'] = self::MODE_REDIRECT;
            } elseif (isset($edit['mode']) && in_array($edit['mode'], array(self::MODE_EMBEDDED, self::MODE_REDIRECT), true)) {
                $row['mode'] = $edit['mode'];
            }
            $table['methods'][$i] = $row;
        }
        return $table;
    }

    // ------------------------------------------------------------------

    /**
     * Modo con que nace una fila.
     *
     * @param string $id
     * @param mixed  $legacy_embedded
     * @return string
     */
    private static function initial_mode($id, $legacy_embedded)
    {
        if (!self::admits_embedded($id)) {
            return self::MODE_REDIRECT;
        }
        if ('SIMPLIFIED_TRANSFER' === $id && 'no' === $legacy_embedded) {
            return self::MODE_REDIRECT;
        }
        return self::MODE_EMBEDDED;
    }

    /**
     * @param array  $row
     * @param string $id
     * @return array
     */
    private static function clean_row(array $row, $id)
    {
        $title = isset($row['title']) && is_scalar($row['title']) ? trim((string) $row['title']) : '';
        if (isset(self::FORMER_DEFAULT_TITLES[$id]) && in_array($title, self::FORMER_DEFAULT_TITLES[$id], true)) {
            $title = '';
        }
        $mode = isset($row['mode']) ? $row['mode'] : '';
        $clean = array(
            'id' => $id,
            'active' => !empty($row['active']),
            'title' => '' === $title ? self::default_title($id) : $title,
            'description' => isset($row['description']) && is_scalar($row['description']) ? (string) $row['description'] : self::DEFAULT_DESCRIPTION,
            'mode' => (self::admits_embedded($id) && self::MODE_EMBEDDED === $mode) ? self::MODE_EMBEDDED : self::MODE_REDIRECT,
        );
        if (!empty($row['new'])) {
            $clean['new'] = true;
        }
        if (!empty($row['missing'])) {
            $clean['missing'] = true;
        }
        return $clean;
    }

    /**
     * @param string[] $ids
     * @return string[]
     */
    private static function clean_ids(array $ids)
    {
        $clean = array();
        foreach ($ids as $id) {
            if (is_scalar($id) && '' !== (string) $id && !WC_Khipu_Methods::is_excluded((string) $id)) {
                $clean[] = (string) $id;
            }
        }
        return array_values(array_unique($clean));
    }

    /**
     * Filas en el orden de visualización (simplificada primero, normal al final).
     *
     * @param array $rows id => fila
     * @return array
     */
    private static function ordered(array $rows)
    {
        $out = array();
        foreach (WC_Khipu_Methods::sort_for_display(array_keys($rows)) as $id) {
            $out[] = $rows[$id];
        }
        return $out;
    }

    /**
     * @param mixed  $receiver_id
     * @param array  $rows
     * @param string $now
     * @return array
     */
    private static function wrap($receiver_id, array $rows, $now)
    {
        return array('receiver_id' => trim((string) $receiver_id), 'fetched_at' => (string) $now, 'methods' => self::ordered($rows));
    }

    /**
     * El texto si tiene hasta $max caracteres (multibyte); si no, cortado a $max, sin elipsis.
     *
     * @param string $text
     * @param int    $max
     * @return string
     */
    private static function length($text)
    {
        return function_exists('mb_strlen') ? mb_strlen((string) $text, 'UTF-8') : strlen((string) $text);
    }

    /**
     * El nombre guardado tal como vuelve del panel sin que nadie lo edite: sin etiquetas, con
     * las entidades HTML resueltas y los espacios unidos.
     *
     * @param mixed $text
     * @return string
     */
    private static function as_posted($text)
    {
        $plain = html_entity_decode(strip_tags((string) $text), ENT_QUOTES, 'UTF-8');
        return trim((string) preg_replace('/\s+/u', ' ', $plain));
    }

    private static function cut($text, $max)
    {
        if (function_exists('mb_strlen') && function_exists('mb_substr')) {
            return mb_strlen($text, 'UTF-8') <= $max ? $text : rtrim(mb_substr($text, 0, $max, 'UTF-8'));
        }
        return strlen($text) <= $max ? $text : rtrim(substr($text, 0, $max));
    }
}
