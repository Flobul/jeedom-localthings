<?php

/**
 * Minimal CBOR codec used by Samsung LocalThings resources.
 *
 * It supports all definite-length values, indefinite strings/arrays/maps,
 * tags and IEEE-754 floats. Byte strings are decoded as PHP strings; command
 * payload strings are encoded as UTF-8 text strings.
 */
class LocalThingsCbor
{
    /**
     * Encode une valeur PHP dans sa représentation binaire CBOR.
     *
     * @param mixed $value Valeur à encoder.
     * @return string Données CBOR.
     * @throws InvalidArgumentException Lorsque le type n'est pas pris en charge.
     */
    public static function encode($value)
    {
        if ($value === null) {
            return "\xF6";
        }
        if ($value === false) {
            return "\xF4";
        }
        if ($value === true) {
            return "\xF5";
        }
        if (is_int($value)) {
            return $value >= 0
                ? self::encodeHead(0, $value)
                : self::encodeHead(1, -1 - $value);
        }
        if (is_float($value)) {
            return "\xFB" . pack('E', $value);
        }
        if (is_string($value)) {
            return self::encodeHead(3, strlen($value)) . $value;
        }
        if (is_array($value)) {
            if (self::isList($value)) {
                $encoded = self::encodeHead(4, count($value));
                foreach ($value as $item) {
                    $encoded .= self::encode($item);
                }
                return $encoded;
            }
            $encoded = self::encodeHead(5, count($value));
            foreach ($value as $key => $item) {
                $encoded .= self::encode($key);
                $encoded .= self::encode($item);
            }
            return $encoded;
        }
        if (is_object($value)) {
            return self::encode(get_object_vars($value));
        }
        throw new InvalidArgumentException(__('Type CBOR non pris en charge', __FILE__));
    }

    /**
     * Décode la première valeur CBOR d'un flux binaire.
     *
     * @param string $data Données CBOR.
     * @param int|null $consumed Nombre d'octets consommés, renseigné par référence.
     * @return mixed Valeur PHP décodée.
     * @throws InvalidArgumentException Lorsque le flux est vide.
     */
    public static function decode($data, &$consumed = null)
    {
        return self::decodeLimited($data, PHP_INT_MAX, PHP_INT_MAX, $consumed);
    }

    /**
     * Décode une valeur CBOR avec des bornes explicites pour une entrée non fiable.
     *
     * @param string $data Données CBOR.
     * @param int $maxDepth Profondeur maximale des conteneurs et tags.
     * @param int $maxItems Nombre maximal de valeurs CBOR décodées.
     * @param int|null $consumed Nombre d'octets consommés, renseigné par référence.
     * @return mixed Valeur PHP décodée.
     */
    public static function decodeLimited($data, $maxDepth, $maxItems, &$consumed = null)
    {
        if (!is_string($data) || $data === '') {
            throw new InvalidArgumentException(__('Données CBOR vides', __FILE__));
        }
        if (!is_int($maxDepth) || $maxDepth < 1 || !is_int($maxItems) || $maxItems < 1) {
            throw new InvalidArgumentException(__('Limites CBOR invalides', __FILE__));
        }
        $offset = 0;
        $items = 0;
        $value = self::decodeValue($data, $offset, false, 0, $maxDepth, $items, $maxItems);
        $consumed = $offset;
        return $value;
    }

    /**
     * Décode une valeur CBOR à partir de l'offset courant.
     *
     * @param string $data Flux CBOR.
     * @param int $offset Position courante, mise à jour par référence.
     * @param bool $allowBreak Autorise le marqueur de fin indéfinie.
     * @return mixed
     */
    private static function decodeValue(
        $data,
        &$offset,
        $allowBreak,
        $depth,
        $maxDepth,
        &$items,
        $maxItems
    )
    {
        if ($depth > $maxDepth) {
            throw new UnexpectedValueException(__('Profondeur CBOR excessive', __FILE__));
        }
        $items++;
        if ($items > $maxItems) {
            throw new UnexpectedValueException(__('Nombre de valeurs CBOR excessif', __FILE__));
        }
        self::requireBytes($data, $offset, 1);
        $initial = ord($data[$offset++]);
        if ($initial === 0xFF) {
            if ($allowBreak) {
                return self::breakMarker();
            }
            throw new UnexpectedValueException(__('Marqueur CBOR break inattendu', __FILE__));
        }

        $major = $initial >> 5;
        $additional = $initial & 0x1F;
        if ($additional === 31 && !in_array($major, array(2, 3, 4, 5), true)) {
            throw new UnexpectedValueException(__('Longueur CBOR indéfinie invalide', __FILE__));
        }

        switch ($major) {
            case 0:
                return self::readLength($data, $offset, $additional);
            case 1:
                return -1 - self::readLength($data, $offset, $additional);
            case 2:
                return self::decodeString($data, $offset, $additional, 2);
            case 3:
                return self::decodeString($data, $offset, $additional, 3);
            case 4:
                return self::decodeArray(
                    $data,
                    $offset,
                    $additional,
                    $depth,
                    $maxDepth,
                    $items,
                    $maxItems
                );
            case 5:
                return self::decodeMap(
                    $data,
                    $offset,
                    $additional,
                    $depth,
                    $maxDepth,
                    $items,
                    $maxItems
                );
            case 6:
                self::readLength($data, $offset, $additional);
                return self::decodeValue(
                    $data,
                    $offset,
                    false,
                    $depth + 1,
                    $maxDepth,
                    $items,
                    $maxItems
                );
            case 7:
                return self::decodeSimple($data, $offset, $additional);
        }
        throw new UnexpectedValueException(__('Type CBOR inconnu', __FILE__));
    }

    /**
     * Décode une chaîne CBOR de longueur définie ou indéfinie.
     *
     * @param string $data Flux CBOR.
     * @param int $offset Position courante, mise à jour par référence.
     * @param int $additional Information de longueur CBOR.
     * @param int $expectedMajor Type majeur attendu.
     * @return string
     */
    private static function decodeString($data, &$offset, $additional, $expectedMajor)
    {
        if ($additional !== 31) {
            $length = self::readLength($data, $offset, $additional);
            self::requireBytes($data, $offset, $length);
            $value = substr($data, $offset, $length);
            $offset += $length;
            return $value;
        }

        $value = '';
        while (true) {
            self::requireBytes($data, $offset, 1);
            if (ord($data[$offset]) === 0xFF) {
                $offset++;
                return $value;
            }
            $initial = ord($data[$offset++]);
            $major = $initial >> 5;
            $chunkAdditional = $initial & 0x1F;
            if ($major !== $expectedMajor || $chunkAdditional === 31) {
                throw new UnexpectedValueException(__('Fragment CBOR de type incorrect', __FILE__));
            }
            $length = self::readLength($data, $offset, $chunkAdditional);
            self::requireBytes($data, $offset, $length);
            $value .= substr($data, $offset, $length);
            $offset += $length;
        }
    }

    /**
     * Décode un tableau CBOR.
     *
     * @param string $data Flux CBOR.
     * @param int $offset Position courante, mise à jour par référence.
     * @param int $additional Information de longueur CBOR.
     * @return array<int,mixed>
     */
    private static function decodeArray(
        $data,
        &$offset,
        $additional,
        $depth,
        $maxDepth,
        &$items,
        $maxItems
    )
    {
        $result = array();
        if ($additional !== 31) {
            $length = self::readLength($data, $offset, $additional);
            for ($index = 0; $index < $length; $index++) {
                $result[] = self::decodeValue(
                    $data,
                    $offset,
                    false,
                    $depth + 1,
                    $maxDepth,
                    $items,
                    $maxItems
                );
            }
            return $result;
        }
        while (true) {
            $item = self::decodeValue(
                $data,
                $offset,
                true,
                $depth + 1,
                $maxDepth,
                $items,
                $maxItems
            );
            if ($item instanceof LocalThingsCborBreakMarker) {
                return $result;
            }
            $result[] = $item;
        }
    }

    /**
     * Décode une table associative CBOR.
     *
     * @param string $data Flux CBOR.
     * @param int $offset Position courante, mise à jour par référence.
     * @param int $additional Information de longueur CBOR.
     * @return array<mixed,mixed>
     */
    private static function decodeMap(
        $data,
        &$offset,
        $additional,
        $depth,
        $maxDepth,
        &$items,
        $maxItems
    )
    {
        $result = array();
        $remaining = $additional === 31
            ? null
            : self::readLength($data, $offset, $additional);
        while ($remaining === null || $remaining > 0) {
            $key = self::decodeValue(
                $data,
                $offset,
                $remaining === null,
                $depth + 1,
                $maxDepth,
                $items,
                $maxItems
            );
            if ($key instanceof LocalThingsCborBreakMarker && $remaining === null) {
                return $result;
            }
            $value = self::decodeValue(
                $data,
                $offset,
                false,
                $depth + 1,
                $maxDepth,
                $items,
                $maxItems
            );
            if (is_int($key) || is_string($key)) {
                $result[$key] = $value;
            } else {
                $result[json_encode($key)] = $value;
            }
            if ($remaining !== null) {
                $remaining--;
            }
        }
        return $result;
    }

    /**
     * Décode une valeur simple ou flottante CBOR.
     *
     * @param string $data Flux CBOR.
     * @param int $offset Position courante, mise à jour par référence.
     * @param int $additional Code de la valeur simple.
     * @return mixed
     */
    private static function decodeSimple($data, &$offset, $additional)
    {
        switch ($additional) {
            case 20:
                return false;
            case 21:
                return true;
            case 22:
            case 23:
                return null;
            case 24:
                self::requireBytes($data, $offset, 1);
                return ord($data[$offset++]);
            case 25:
                self::requireBytes($data, $offset, 2);
                $raw = unpack('n', substr($data, $offset, 2))[1];
                $offset += 2;
                return self::decodeHalfFloat($raw);
            case 26:
                self::requireBytes($data, $offset, 4);
                $value = unpack('G', substr($data, $offset, 4))[1];
                $offset += 4;
                return $value;
            case 27:
                self::requireBytes($data, $offset, 8);
                $value = unpack('E', substr($data, $offset, 8))[1];
                $offset += 8;
                return $value;
            case 31:
                throw new UnexpectedValueException(__('Marqueur CBOR break inattendu', __FILE__));
            default:
                return $additional;
        }
    }

    /**
     * Convertit un flottant IEEE-754 demi-précision en nombre PHP.
     *
     * @param int $raw Mot binaire sur 16 bits.
     * @return float
     */
    private static function decodeHalfFloat($raw)
    {
        $sign = ($raw & 0x8000) ? -1 : 1;
        $exponent = ($raw >> 10) & 0x1F;
        $fraction = $raw & 0x03FF;
        if ($exponent === 0) {
            return $sign * pow(2, -14) * ($fraction / 1024);
        }
        if ($exponent === 31) {
            return $fraction === 0 ? $sign * INF : NAN;
        }
        return $sign * pow(2, $exponent - 15) * (1 + ($fraction / 1024));
    }

    /**
     * Lit une longueur ou un entier CBOR encodé dans l'en-tête.
     *
     * @param string $data Flux CBOR.
     * @param int $offset Position courante, mise à jour par référence.
     * @param int $additional Information additionnelle CBOR.
     * @return int|null `null` pour une longueur indéfinie.
     */
    private static function readLength($data, &$offset, $additional)
    {
        if ($additional < 24) {
            return $additional;
        }
        if ($additional === 24) {
            self::requireBytes($data, $offset, 1);
            return ord($data[$offset++]);
        }
        if ($additional === 25) {
            self::requireBytes($data, $offset, 2);
            $value = unpack('n', substr($data, $offset, 2))[1];
            $offset += 2;
            return $value;
        }
        if ($additional === 26) {
            self::requireBytes($data, $offset, 4);
            $value = unpack('N', substr($data, $offset, 4))[1];
            $offset += 4;
            return $value;
        }
        if ($additional === 27) {
            self::requireBytes($data, $offset, 8);
            $parts = unpack('Nhigh/Nlow', substr($data, $offset, 8));
            $offset += 8;
            if (PHP_INT_SIZE < 8 || $parts['high'] > 0x7FFFFFFF) {
                throw new OverflowException(__('Entier CBOR hors capacité PHP', __FILE__));
            }
            return ($parts['high'] << 32) | $parts['low'];
        }
        if ($additional === 31) {
            return null;
        }
        throw new UnexpectedValueException(__('Longueur CBOR réservée', __FILE__));
    }

    /**
     * Construit l'en-tête CBOR d'un type majeur et de sa longueur.
     *
     * @param int $major Type majeur CBOR.
     * @param int $value Longueur ou valeur entière positive.
     * @return string
     */
    private static function encodeHead($major, $value)
    {
        if (!is_int($value) || $value < 0) {
            throw new InvalidArgumentException(__('Longueur CBOR invalide', __FILE__));
        }
        $prefix = $major << 5;
        if ($value < 24) {
            return chr($prefix | $value);
        }
        if ($value <= 0xFF) {
            return chr($prefix | 24) . chr($value);
        }
        if ($value <= 0xFFFF) {
            return chr($prefix | 25) . pack('n', $value);
        }
        if ($value <= 0xFFFFFFFF) {
            return chr($prefix | 26) . pack('N', $value);
        }
        return chr($prefix | 27)
            . pack('N2', ($value >> 32) & 0xFFFFFFFF, $value & 0xFFFFFFFF);
    }

    /**
     * Vérifie qu'un tableau PHP possède des clés numériques consécutives.
     *
     * @param array<mixed> $value Tableau à vérifier.
     * @return bool
     */
    private static function isList($value)
    {
        $index = 0;
        foreach ($value as $key => $unused) {
            if ($key !== $index++) {
                return false;
            }
        }
        return true;
    }

    /**
     * Vérifie que le flux contient encore le nombre d'octets demandé.
     *
     * @param string $data Flux binaire.
     * @param int $offset Position de lecture.
     * @param int $length Nombre d'octets requis.
     * @return void
     * @throws UnderflowException Lorsque le flux est tronqué.
     */
    private static function requireBytes($data, $offset, $length)
    {
        if ($length < 0 || $offset < 0 || strlen($data) - $offset < $length) {
            throw new UnderflowException(__('Données CBOR tronquées', __FILE__));
        }
    }

    /**
     * Retourne le marqueur interne représentant une fin CBOR indéfinie.
     *
     * @return LocalThingsCborBreakMarker
     */
    private static function breakMarker()
    {
        static $marker = null;
        if ($marker === null) {
            $marker = new LocalThingsCborBreakMarker();
        }
        return $marker;
    }
}

/**
 * Marqueur interne utilisé pendant le décodage des collections CBOR indéfinies.
 */
final class LocalThingsCborBreakMarker
{
}

/**
 * Encode et décode les messages CoAP échangés avec les appareils LocalThings.
 */
class LocalThingsCoap
{
    public const TYPE_CON = 0;
    public const TYPE_NON = 1;
    public const TYPE_ACK = 2;
    public const TYPE_RST = 3;

    public const METHOD_GET = 0x01;
    public const METHOD_POST = 0x02;
    public const METHOD_PUT = 0x03;

    public const OPTION_OBSERVE = 6;
    public const OPTION_URI_PATH = 11;
    public const OPTION_CONTENT_FORMAT = 12;
    public const OPTION_URI_QUERY = 15;
    public const OPTION_ACCEPT = 17;
    public const OPTION_BLOCK2 = 23;
    public const OPTION_SIZE2 = 28;

    public const CONTENT_FORMAT_CBOR = 60;
    public const BLOCK_SZX = 6;

    /**
     * Construit une trame CoAP complète.
     *
     * @param int $type Type de message CoAP.
     * @param int $code Code de méthode ou de réponse.
     * @param int $messageId Identifiant du message.
     * @param string $token Jeton de corrélation.
     * @param array<int,array{0:int,1:string}> $options Options CoAP.
     * @param string $payload Charge utile binaire.
     * @return string
     */
    public static function build($type, $code, $messageId, $token, $options = array(), $payload = '')
    {
        $tokenLength = strlen($token);
        if ($tokenLength > 8) {
            throw new InvalidArgumentException(__('Jeton CoAP trop long', __FILE__));
        }
        if ($type < 0 || $type > 3 || $code < 0 || $code > 255) {
            throw new InvalidArgumentException(__('En-tête CoAP invalide', __FILE__));
        }
        $header = chr(0x40 | (($type & 0x03) << 4) | $tokenLength)
            . chr($code)
            . pack('n', $messageId & 0xFFFF);
        $packet = $header . $token . self::encodeOptions($options);
        if ($payload !== '') {
            $packet .= "\xFF" . $payload;
        }
        return $packet;
    }

    /**
     * Analyse une trame CoAP binaire.
     *
     * @param string $data Trame reçue.
     * @return array<string,mixed> En-tête, options et charge utile.
     */
    public static function parse($data)
    {
        if (!is_string($data) || strlen($data) < 4) {
            throw new UnderflowException(__('Trame CoAP tronquée', __FILE__));
        }
        $first = ord($data[0]);
        $version = $first >> 6;
        if ($version !== 1) {
            throw new UnexpectedValueException(__('Version CoAP non prise en charge', __FILE__));
        }
        $tokenLength = $first & 0x0F;
        if ($tokenLength > 8 || strlen($data) < 4 + $tokenLength) {
            throw new UnexpectedValueException(__('Longueur de jeton CoAP invalide', __FILE__));
        }

        $result = array(
            'type' => ($first >> 4) & 0x03,
            'code' => ord($data[1]),
            'message_id' => unpack('n', substr($data, 2, 2))[1],
            'token' => substr($data, 4, $tokenLength),
            'options' => array(),
            'payload' => '',
            'payload_offset' => null,
        );

        $offset = 4 + $tokenLength;
        $previous = 0;
        $length = strlen($data);
        while ($offset < $length) {
            $byte = ord($data[$offset++]);
            if ($byte === 0xFF) {
                $result['payload_offset'] = $offset;
                $result['payload'] = substr($data, $offset);
                return $result;
            }
            $delta = self::decodeExtended($data, $offset, $byte >> 4);
            $optionLength = self::decodeExtended($data, $offset, $byte & 0x0F);
            if ($offset + $optionLength > $length) {
                throw new UnderflowException(__('Option CoAP tronquée', __FILE__));
            }
            $number = $previous + $delta;
            $result['options'][] = array(
                'number' => $number,
                'value' => substr($data, $offset, $optionLength),
            );
            $offset += $optionLength;
            $previous = $number;
        }
        return $result;
    }

    /**
     * Returns the exact frame length when CoAP carries a non-final Block2
     * response, null for a complete variable-length frame, or 0 while its
     * header/options are incomplete.
     *
     * @param string $data Tampon CoAP courant.
     * @return int|null Longueur attendue, `0` si incomplète ou `null` si variable.
     */
    public static function streamFrameLength($data)
    {
        if (!is_string($data) || strlen($data) < 4) {
            return 0;
        }
        try {
            $packet = self::parse($data);
        } catch (Exception $exception) {
            return 0;
        }
        if (
            $packet['type'] === self::TYPE_ACK
            && $packet['code'] === 0
            && $packet['token'] === ''
            && $packet['payload'] === ''
        ) {
            return 4;
        }
        if ($packet['payload_offset'] === null) {
            return null;
        }
        $blocks = self::optionValues($packet, self::OPTION_BLOCK2);
        if (count($blocks) === 0) {
            return null;
        }
        $blockValue = self::uintOption($blocks[0]);
        $more = (($blockValue >> 3) & 1) === 1;
        $szx = $blockValue & 0x07;
        if (!$more || $szx > 6) {
            return null;
        }
        return (int) $packet['payload_offset'] + (1 << ($szx + 4));
    }

    /**
     * Extrait toutes les valeurs d'une option CoAP.
     *
     * @param array<string,mixed> $packet Paquet analysé.
     * @param int $number Numéro de l'option.
     * @return string[]
     */
    public static function optionValues($packet, $number)
    {
        $values = array();
        foreach ($packet['options'] ?? array() as $option) {
            if ((int) ($option['number'] ?? -1) === (int) $number) {
                $values[] = (string) ($option['value'] ?? '');
            }
        }
        return $values;
    }

    /**
     * Décode un entier non signé contenu dans une option CoAP.
     *
     * @param string $value Valeur binaire de l'option.
     * @return int
     */
    public static function uintOption($value)
    {
        $length = strlen($value);
        if ($length === 0) {
            return 0;
        }
        if ($length > 4) {
            throw new OverflowException(__('Option CoAP entière trop grande', __FILE__));
        }
        $result = 0;
        for ($index = 0; $index < $length; $index++) {
            $result = ($result << 8) | ord($value[$index]);
        }
        return $result;
    }

    /**
     * Encode un entier non signé pour une option CoAP.
     *
     * @param int $value Entier à encoder.
     * @return string
     */
    public static function encodeUint($value)
    {
        $value = (int) $value;
        if ($value < 0) {
            throw new InvalidArgumentException(__('Option CoAP négative', __FILE__));
        }
        if ($value === 0) {
            return '';
        }
        $result = '';
        while ($value > 0) {
            $result = chr($value & 0xFF) . $result;
            $value >>= 8;
        }
        return $result;
    }

    /**
     * Construit la valeur d'une option Block2.
     *
     * @param int $number Numéro du bloc.
     * @param bool $more Indique que d'autres blocs suivent.
     * @param int $szx Exposant de taille du bloc.
     * @return string
     */
    public static function blockValue($number, $more = false, $szx = self::BLOCK_SZX)
    {
        return self::encodeUint(
            (((int) $number) << 4)
            | ($more ? 0x08 : 0)
            | ((int) $szx & 0x07)
        );
    }

    /**
     * Formate un code CoAP sous la forme `classe.détail`.
     *
     * @param int $code Code binaire CoAP.
     * @return string
     */
    public static function formatCode($code)
    {
        return ((int) $code >> 5) . '.' . str_pad((string) ((int) $code & 0x1F), 2, '0', STR_PAD_LEFT);
    }

    /**
     * Trie et encode une liste d'options CoAP.
     *
     * @param array<int,array{0:int,1:string}> $options Options à encoder.
     * @return string
     */
    private static function encodeOptions($options)
    {
        $indexed = array();
        foreach ($options as $index => $option) {
            $indexed[] = array('index' => $index, 'option' => $option);
        }
        usort($indexed, function ($left, $right) {
            $comparison = ((int) $left['option'][0]) <=> ((int) $right['option'][0]);
            return $comparison !== 0 ? $comparison : $left['index'] <=> $right['index'];
        });
        $result = '';
        $previous = 0;
        foreach ($indexed as $row) {
            $option = $row['option'];
            if (!is_array($option) || count($option) < 2) {
                throw new InvalidArgumentException(__('Option CoAP invalide', __FILE__));
            }
            $number = (int) $option[0];
            $value = (string) $option[1];
            if ($number < $previous) {
                throw new InvalidArgumentException(__('Ordre des options CoAP invalide', __FILE__));
            }
            list($deltaNibble, $deltaExtension) = self::encodeExtended($number - $previous);
            list($lengthNibble, $lengthExtension) = self::encodeExtended(strlen($value));
            $result .= chr(($deltaNibble << 4) | $lengthNibble)
                . $deltaExtension
                . $lengthExtension
                . $value;
            $previous = $number;
        }
        return $result;
    }

    /**
     * Encode un delta ou une longueur étendue CoAP.
     *
     * @param int $value Valeur à encoder.
     * @return array{0:int,1:string} Nibble et extension binaire.
     */
    private static function encodeExtended($value)
    {
        if ($value < 13) {
            return array($value, '');
        }
        if ($value < 269) {
            return array(13, chr($value - 13));
        }
        if ($value <= 65804) {
            return array(14, pack('n', $value - 269));
        }
        throw new OverflowException(__('Option CoAP trop volumineuse', __FILE__));
    }

    /**
     * Décode un delta ou une longueur étendue CoAP.
     *
     * @param string $data Trame CoAP.
     * @param int $offset Position courante, mise à jour par référence.
     * @param int $nibble Valeur courte de l'en-tête.
     * @return int
     */
    private static function decodeExtended($data, &$offset, $nibble)
    {
        if ($nibble < 13) {
            return $nibble;
        }
        if ($nibble === 13) {
            if ($offset >= strlen($data)) {
                throw new UnderflowException(__('Extension CoAP tronquée', __FILE__));
            }
            return 13 + ord($data[$offset++]);
        }
        if ($nibble === 14) {
            if ($offset + 2 > strlen($data)) {
                throw new UnderflowException(__('Extension CoAP tronquée', __FILE__));
            }
            $value = unpack('n', substr($data, $offset, 2))[1];
            $offset += 2;
            return 269 + $value;
        }
        throw new UnexpectedValueException(__('Nibble CoAP réservé', __FILE__));
    }
}

class LocalThingsOperationDeadlineExceeded extends RuntimeException
{
    public function remoteCode() { return 'DEADLINE_EXCEEDED'; }
    // Une échéance levée pendant le traitement ne prouve pas l'absence d'effet.
    // Les requêtes expirées avant traitement sont rejetées séparément par le démon.
    public function retryable() { return false; }
    public function phase() { return 'ipc'; }
}

/** Échéance coopérative de la requête IPC traitée par le démon. */
class LocalThingsOperationDeadline
{
    private static $expiresAt = 0.0;

    public static function setEpochMilliseconds($expiresAtMs)
    {
        self::$expiresAt = max(0.0, ((float) $expiresAtMs) / 1000.0);
    }

    public static function clear()
    {
        self::$expiresAt = 0.0;
    }

    public static function checkpoint()
    {
        if (self::$expiresAt > 0.0 && microtime(true) >= self::$expiresAt) {
            throw new LocalThingsOperationDeadlineExceeded('Délai de la requête IPC dépassé');
        }
    }

    public static function timeout($requestedSeconds)
    {
        self::checkpoint();
        $requestedSeconds = max(0.01, (float) $requestedSeconds);
        if (self::$expiresAt <= 0.0) { return $requestedSeconds; }
        return max(0.01, min($requestedSeconds, self::$expiresAt - microtime(true)));
    }

    public static function sleepMicros($microseconds)
    {
        $remaining = max(0, (int) $microseconds);
        while ($remaining > 0) {
            self::checkpoint();
            $chunk = min($remaining, 100000);
            usleep($chunk);
            $remaining -= $chunk;
        }
        self::checkpoint();
    }
}

/**
 * Gère une session CoAP corrélée au-dessus d'un transport DTLS LocalThings.
 */
class LocalThingsSession
{
    private const RESPONSE_TIMEOUT = 4.0;
    private const MAX_ATTEMPTS = 3;
    private const MAX_BLOCKS = 32;

    private $transport;
    private $messageId;
    private $tokenCounter;
    private $lastSend = 0.0;
    private $logger;

    /**
     * Initialise une session et ses compteurs de messages.
     *
     * @param LocalThingsDtlsClient $transport Transport DTLS connecté à l'appareil.
     * @param callable|null $logger Fonction de journalisation facultative.
     */
    public function __construct(LocalThingsDtlsClient $transport, $logger = null)
    {
        $this->transport = $transport;
        $this->messageId = random_int(0, 0xFFFF);
        $this->tokenCounter = random_int(0, 0x7FFFFFFF);
        $this->logger = is_callable($logger) ? $logger : null;
    }

    /** Port UDP source du transport DTLS sous-jacent. */
    public function localPort()
    {
        return $this->transport !== null ? $this->transport->localPort() : 0;
    }

    /**
     * Indique si la session DTLS est établie et le processus OpenSSL actif.
     *
     * Permet d'omettre la négociation entre deux rafraîchissements lorsque
     * la session maintenue est encore vivante.
     *
     * @return bool
     */
    public function isConnected()
    {
        return $this->transport !== null && $this->transport->isConnected();
    }

    /**
     * Établit la connexion DTLS sous-jacente.
     *
     * @param float $timeout Délai maximal en secondes.
     * @return void
     */
    public function connect($timeout = 12.0)
    {
        $this->transport->connect(LocalThingsOperationDeadline::timeout($timeout));
    }

    /**
     * Lit une ressource CoAP et assemble ses éventuels blocs Block2.
     *
     * @param string|string[] $pathSegments Chemin de la ressource.
     * @param float $timeout Délai global en secondes.
     * @param string[] $query Paramètres URI-Query.
     * @return array{0:int,1:string} Code CoAP et charge utile.
     */
    public function get($pathSegments, $timeout = 25.0, $query = array())
    {
        $timeout = LocalThingsOperationDeadline::timeout($timeout);
        $pathSegments = $this->normalizePath($pathSegments);
        $pathLabel = '/' . implode('/', $pathSegments);
        $started = microtime(true);
        $this->log('debug', sprintf(__('[CoAP] GET %s démarré', __FILE__), $pathLabel));
        $token = $this->nextToken();
        $payload = '';
        $block = 0;
        $szx = LocalThingsCoap::BLOCK_SZX;
        $deadline = microtime(true) + max(1.0, (float) $timeout);
        $lastCode = 0;
        $etag = null;

        while (true) {
            if ($block > 0) {
                $this->pace();
            }
            $options = array();
            foreach ($pathSegments as $segment) {
                $options[] = array(LocalThingsCoap::OPTION_URI_PATH, $segment);
            }
            foreach ((array) $query as $value) {
                $options[] = array(LocalThingsCoap::OPTION_URI_QUERY, (string) $value);
            }
            $options[] = array(
                LocalThingsCoap::OPTION_ACCEPT,
                LocalThingsCoap::encodeUint(LocalThingsCoap::CONTENT_FORMAT_CBOR)
            );
            if ($block > 0) {
                $options[] = array(
                    LocalThingsCoap::OPTION_BLOCK2,
                    LocalThingsCoap::blockValue($block, false, $szx)
                );
            }
            $response = $this->exchange(
                LocalThingsCoap::METHOD_GET,
                $token,
                $options,
                '',
                $deadline,
                $block
            );
            $lastCode = (int) $response['code'];
            if (($lastCode >> 5) === 2) {
                $tags = LocalThingsCoap::optionValues($response, 4);
                $currentTag = $tags ? $tags[0] : null;
                if ($block > 0 && $etag !== null && $currentTag !== $etag) {
                    throw new RuntimeException(__('Représentation CoAP modifiée entre deux blocs', __FILE__));
                }
                if ($block === 0) { $etag = $currentTag; }
            }
            $payload .= (string) $response['payload'];
            if (strlen($payload) > 262144) {
                throw new RuntimeException(__('Réponse CoAP trop volumineuse', __FILE__));
            }
            $this->log(
                'debug',
                sprintf(
                    __('[CoAP] GET %1$s bloc=%2$d -> %3$s, payload=%4$d octets', __FILE__),
                    $pathLabel,
                    $block,
                    LocalThingsCoap::formatCode($lastCode),
                    strlen((string) $response['payload'])
                )
            );
            if (($lastCode >> 5) !== 2) {
                return array($lastCode, $payload);
            }
            $blockOptions = LocalThingsCoap::optionValues($response, LocalThingsCoap::OPTION_BLOCK2);
            $more = false;
            if (count($blockOptions) > 0) {
                $value = LocalThingsCoap::uintOption($blockOptions[0]);
                $more = (($value >> 3) & 1) === 1;
                $szx = $value & 0x07;
            }
            if (!$more) {
                $this->log(
                    'debug',
                    sprintf(
                        __('[CoAP] GET %1$s terminé en %2$d ms, %3$d octets, %4$d bloc(s)', __FILE__),
                        $pathLabel,
                        (int) round((microtime(true) - $started) * 1000),
                        strlen($payload),
                        $block + 1
                    )
                );
                return array($lastCode, $payload);
            }
            $block++;
            if ($block >= self::MAX_BLOCKS) {
                throw new RuntimeException(__('Réponse CoAP supérieure à ', __FILE__) . self::MAX_BLOCKS . ' blocs');
            }
        }
    }

    /**
     * Écrit une valeur CBOR sur une ressource CoAP.
     *
     * @param string|string[] $pathSegments Chemin de la ressource.
     * @param mixed $value Valeur PHP à encoder en CBOR.
     * @param float $timeout Délai global en secondes.
     * @return array{0:int,1:string} Code CoAP et charge utile.
     */
    public function post($pathSegments, $value, $timeout = 15.0)
    {
        return $this->writeRequest(LocalThingsCoap::METHOD_POST, 'POST', $pathSegments, $value, $timeout);
    }

    /** Écrit une valeur CBOR avec la méthode CoAP PUT. */
    public function put($pathSegments, $value, $timeout = 15.0)
    {
        return $this->writeRequest(LocalThingsCoap::METHOD_PUT, 'PUT', $pathSegments, $value, $timeout);
    }

    /** Exécute une écriture CBOR POST ou PUT. */
    private function writeRequest($method, $methodLabel, $pathSegments, $value, $timeout)
    {
        $timeout = LocalThingsOperationDeadline::timeout($timeout);
        $pathSegments = $this->normalizePath($pathSegments);
        $pathLabel = '/' . implode('/', $pathSegments);
        $this->log('debug', sprintf(__('[CoAP] %1$s %2$s démarré', __FILE__), $methodLabel, $pathLabel));
        $token = $this->nextToken();
        $options = array();
        foreach ($pathSegments as $segment) {
            $options[] = array(LocalThingsCoap::OPTION_URI_PATH, $segment);
        }
        $options[] = array(
            LocalThingsCoap::OPTION_CONTENT_FORMAT,
            LocalThingsCoap::encodeUint(LocalThingsCoap::CONTENT_FORMAT_CBOR)
        );
        $options[] = array(
            LocalThingsCoap::OPTION_ACCEPT,
            LocalThingsCoap::encodeUint(LocalThingsCoap::CONTENT_FORMAT_CBOR)
        );
        $response = $this->exchange(
            $method,
            $token,
            $options,
            LocalThingsCbor::encode($value),
            microtime(true) + max(1.0, (float) $timeout)
        );
        $this->log(
            'debug',
            sprintf(
                __('[CoAP] %1$s %2$s -> %3$s, payload=%4$d octets', __FILE__),
                $methodLabel,
                $pathLabel,
                LocalThingsCoap::formatCode((int) $response['code']),
                strlen((string) $response['payload'])
            )
        );
        return array((int) $response['code'], (string) $response['payload']);
    }

    /**
     * Ferme le transport DTLS associé.
     *
     * @return void
     */
    public function close()
    {
        $this->transport->close();
    }

    /**
     * Exécute un échange CoAP confirmable avec retransmissions.
     *
     * @param int $method Méthode CoAP.
     * @param string $token Jeton de corrélation.
     * @param array<int,array{0:int,1:string}> $options Options de la requête.
     * @param string $payload Charge utile binaire.
     * @param float $deadline Échéance absolue issue de `microtime(true)`.
     * @param int|null $expectedBlock Numéro Block2 attendu.
     * @return array<string,mixed> Réponse CoAP analysée.
     */
    private function exchange($method, $token, $options, $payload, $deadline, $expectedBlock = null)
    {
        $messageId = $this->nextMessageId();
        $packet = LocalThingsCoap::build(
            LocalThingsCoap::TYPE_CON, $method, $messageId, $token, $options, $payload
        );
        for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++) {
            // RFC 7252 : une retransmission conserve MID, token et octets.
            // Espacer aussi les ressources distinctes, pas seulement les blocs.
            $this->pace();
            if (microtime(true) >= $deadline) { break; }
            $this->transport->write($packet);
            $this->log(
                'debug',
                sprintf(
                    __('[CoAP] Requête MID=%1$d, tentative=%2$d, paquet=%3$d octets', __FILE__),
                    $messageId,
                    $attempt,
                    strlen($packet)
                )
            );
            $this->lastSend = microtime(true);
            $attemptDeadline = min($deadline, microtime(true) + self::RESPONSE_TIMEOUT);
            while (microtime(true) < $attemptDeadline) {
                $frame = $this->transport->readFrame($attemptDeadline - microtime(true));
                if ($frame === null || strlen($frame) < 4) {
                    continue;
                }
                try {
                    $response = LocalThingsCoap::parse($frame);
                } catch (Exception $exception) {
                    continue;
                }
                if ($response['message_id'] === $messageId && $response['code'] === 0
                    && $response['token'] === '' && $response['payload'] === '' && !$response['options']) {
                    if ($response['type'] === LocalThingsCoap::TYPE_RST) {
                        throw new RuntimeException(__('Requête CoAP refusée', __FILE__));
                    }
                    if ($response['type'] === LocalThingsCoap::TYPE_ACK) {
                        $attemptDeadline = $deadline;
                    }
                    continue;
                }
                if (!in_array($response['code'] >> 5, array(2, 4, 5), true)
                    || $response['type'] === LocalThingsCoap::TYPE_RST
                    || !hash_equals($token, (string) $response['token'])
                    || ($response['type'] === LocalThingsCoap::TYPE_ACK && $response['message_id'] !== $messageId)) {
                    continue;
                }
                if ($response['type'] === LocalThingsCoap::TYPE_CON) {
                    $this->transport->write(LocalThingsCoap::build(LocalThingsCoap::TYPE_ACK, 0,
                        $response['message_id'], '', array()));
                }
                if (
                    hash_equals($token, (string) $response['token'])
                    && $this->matchesExpectedBlock($response, $expectedBlock)
                ) {
                    return $response;
                }
            }
            if (microtime(true) >= $deadline) {
                break;
            }
            $this->log('debug', __('[CoAP] Pas de réponse, retransmission', __FILE__));
        }
        throw new RuntimeException(__('Délai de réponse CoAP dépassé', __FILE__));
    }

    /**
     * Vérifie qu'une réponse correspond au bloc demandé.
     *
     * @param array<string,mixed> $response Réponse CoAP.
     * @param int|null $expectedBlock Bloc attendu.
     * @return bool
     */
    private function matchesExpectedBlock($response, $expectedBlock)
    {
        if ($expectedBlock === null || ($response['code'] >> 5) !== 2) {
            return true;
        }
        $values = LocalThingsCoap::optionValues($response, LocalThingsCoap::OPTION_BLOCK2);
        if (count($values) === 0) {
            return (int) $expectedBlock === 0;
        }
        $actualBlock = LocalThingsCoap::uintOption($values[0]) >> 4;
        if ($actualBlock === (int) $expectedBlock) {
            return true;
        }
        $this->log(
            'debug',
            sprintf(
                __('[CoAP] Réponse Block2 retardée ignorée : attendue=%1$d, reçue=%2$d', __FILE__),
                (int) $expectedBlock,
                $actualBlock
            )
        );
        return false;
    }

    /**
     * Respecte un délai minimal entre deux blocs successifs.
     *
     * @return void
     */
    private function pace()
    {
        $remaining = 0.2 - (microtime(true) - $this->lastSend);
        if ($remaining > 0) {
            usleep((int) ($remaining * 1000000));
        }
    }

    /**
     * Normalise un chemin CoAP en segments non vides.
     *
     * @param string|string[] $path Chemin à normaliser.
     * @return string[]
     */
    private function normalizePath($path)
    {
        if (is_string($path)) {
            $path = explode('/', trim($path, '/'));
        }
        $result = array();
        foreach ((array) $path as $segment) {
            $segment = trim((string) $segment);
            if ($segment !== '') {
                $result[] = $segment;
            }
        }
        return $result;
    }

    /**
     * Génère le prochain identifiant de message CoAP sur 16 bits.
     *
     * @return int
     */
    private function nextMessageId()
    {
        $this->messageId = ($this->messageId + 1) & 0xFFFF;
        return $this->messageId;
    }

    /**
     * Génère le prochain jeton de corrélation CoAP.
     *
     * @return string Jeton binaire sur quatre octets.
     */
    private function nextToken()
    {
        $this->tokenCounter = ($this->tokenCounter + 1) & 0xFFFFFFFF;
        return pack('N', $this->tokenCounter);
    }

    /**
     * Transmet un message au journaliseur injecté.
     *
     * @param string $level Niveau de journalisation.
     * @param string $message Message à écrire.
     * @return void
     */
    private function log($level, $message)
    {
        if ($this->logger === null) {
            return;
        }
        call_user_func($this->logger, (string) $level, substr((string) $message, 0, 1800));
    }
}
