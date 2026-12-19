<?php

declare(strict_types=1);

namespace TinyTickets\Support;

use RuntimeException;

/**
 * Offline, dependency-free renderer for uncompressed or deflate-compressed
 * draw.io XML into sanitized inline SVG. Labels and styles are parsed and
 * re-emitted through a strict whitelist; raw SVG/HTML from the file is never
 * trusted or passed through.
 */
final class DrawioRenderer
{
    public const MAX_CELLS = 1500;

    /**
     * Parse :::drawio{"fileId":"...", "caption":"...", "height":360} embeds.
     *
     * @return array{blocks:array<int,array<string,mixed>>,errors:string[],fileIds:string[]}
     */
    public static function parseEmbeds(string $markdown): array
    {
        $lines = preg_split('/\r\n|\r|\n/', $markdown) ?: [];
        $blocks = [];
        $errors = [];
        $fileIds = [];
        $fenceChar = null;
        foreach ($lines as $index => $line) {
            $trimmed = trim((string) $line);
            if (preg_match('/^(`{3,}|~{3,})/', $trimmed, $fenceMatch) === 1) {
                $char = $fenceMatch[1][0];
                if ($fenceChar === null) {
                    $fenceChar = $char;
                } elseif ($fenceChar === $char) {
                    $fenceChar = null;
                }
                continue;
            }
            if ($fenceChar !== null || !str_starts_with($trimmed, ':::drawio')) {
                continue;
            }
            $rest = trim(substr($trimmed, strlen(':::drawio')));
            $lineNo = $index + 1;
            if ($rest === '' || $rest[0] !== '{' || substr($rest, -1) !== '}') {
                $errors[] = sprintf('Line %d: draw.io embed must use :::drawio{"fileId":"..."}.', $lineNo);
                continue;
            }
            $config = json_decode($rest, true);
            if (!is_array($config)) {
                $errors[] = sprintf('Line %d: draw.io embed configuration must be valid JSON.', $lineNo);
                continue;
            }
            $fileId = trim((string) ($config['fileId'] ?? ''));
            if ($fileId === '' || preg_match('/^[A-Za-z0-9_]+$/', $fileId) !== 1) {
                $errors[] = sprintf('Line %d: draw.io embed requires a valid fileId.', $lineNo);
                continue;
            }
            $caption = isset($config['caption']) ? trim((string) $config['caption']) : '';
            if (mb_strlen($caption) > 300) {
                $errors[] = sprintf('Line %d: draw.io caption must be 300 characters or fewer.', $lineNo);
                continue;
            }
            $height = null;
            if (array_key_exists('height', $config) && $config['height'] !== null && $config['height'] !== '') {
                if (!is_numeric($config['height'])) {
                    $errors[] = sprintf('Line %d: draw.io height must be a number between 80 and 2000.', $lineNo);
                    continue;
                }
                $height = max(80, min(2000, (int) $config['height']));
            }
            $blocks[] = ['line' => $lineNo, 'fileId' => $fileId, 'caption' => $caption, 'height' => $height];
            $fileIds[$fileId] = true;
        }
        return ['blocks' => $blocks, 'errors' => $errors, 'fileIds' => array_keys($fileIds)];
    }

    /** @return string[] */
    public static function embedFileIds(string $markdown): array
    {
        return self::parseEmbeds($markdown)['fileIds'];
    }

    /** @param array<string, string> $fileMap */
    public static function rewriteEmbedFileIds(string $markdown, array $fileMap): string
    {
        $rewritten = preg_replace_callback('/^([ \t]*:::[ \t]*drawio[ \t]*)(\{[^\r\n]*\})([ \t]*)$/m', static function (array $match) use ($fileMap): string {
            $config = json_decode($match[2], true);
            if (!is_array($config) || !is_string($config['fileId'] ?? null) || !isset($fileMap[$config['fileId']])) {
                return $match[0];
            }
            $config['fileId'] = $fileMap[$config['fileId']];
            return $match[1] . (string) json_encode($config, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . $match[3];
        }, $markdown);
        return is_string($rewritten) ? $rewritten : $markdown;
    }

    /**
     * Render the first page of a draw.io diagram into offline sanitized SVG.
     *
     * @return array{svg:string,width:int,height:int,title:string,diagramName:string,pageCount:int,cellCount:int,warnings:string[]}
     */
    public static function render(string $xml): array
    {
        $parsed = self::parseDiagram($xml);
        $model = $parsed['model'];
        $diagramName = $parsed['diagramName'];
        $warnings = $parsed['warnings'];
        $cells = [];
        $root = self::firstChildByName($model, 'root');
        if ($root === null) {
            throw new RuntimeException('The draw.io diagram has no mxGraphModel root element.');
        }
        $cellCount = 0;
        foreach ($root['children'] as $child) {
            $name = $child['name'];
            $cellNode = null;
            $wrapper = null;
            if ($name === 'mxcell') {
                $cellNode = $child;
            } elseif (in_array($name, ['object', 'userobject'], true)) {
                $wrapper = $child;
                $cellNode = self::firstChildByName($child, 'mxcell');
            }
            if ($cellNode === null) {
                continue;
            }
            $cellCount++;
            if ($cellCount > self::MAX_CELLS) {
                throw new RuntimeException(sprintf('The draw.io diagram exceeds the %d cell render limit.', self::MAX_CELLS));
            }
            $id = trim(self::attr($cellNode, 'id'));
            if ($id === '') {
                $id = trim(self::attr($wrapper, 'id'));
            }
            if ($id === '') {
                continue;
            }
            $label = self::attr($cellNode, 'value');
            if ($wrapper !== null && array_key_exists('label', $wrapper['attrs'])) {
                $label = self::attr($wrapper, 'label');
            }
            $style = self::parseStyle(self::attr($cellNode, 'style'));
            $visible = self::attr($cellNode, 'visible') !== '0' && ($style['visible'] ?? '1') !== '0';
            $cells[$id] = [
                'id' => $id,
                'parent' => trim(self::attr($cellNode, 'parent')),
                'vertex' => self::attr($cellNode, 'vertex') === '1',
                'edge' => self::attr($cellNode, 'edge') === '1',
                'source' => trim(self::attr($cellNode, 'source')),
                'target' => trim(self::attr($cellNode, 'target')),
                'value' => $label,
                'style' => $style,
                'visible' => $visible,
                'geometry' => self::geometry($cellNode),
            ];
        }
        if ($cellCount === 0) {
            throw new RuntimeException('The draw.io diagram does not contain any cells.');
        }
        $resolved = [];
        $resolveVertex = static function (string|int $id, array &$stack = []) use (&$resolveVertex, &$cells, &$resolved): ?array {
            $id = (string) $id;
            if (isset($resolved[$id])) {
                return $resolved[$id];
            }
            if (!isset($cells[$id]) || !$cells[$id]['vertex'] || !$cells[$id]['visible'] || isset($stack[$id])) {
                return null;
            }
            $stack[$id] = true;
            $cell = $cells[$id];
            $geometry = $cell['geometry'];
            if ($geometry === null) {
                unset($stack[$id]);
                return null;
            }
            $offsetX = 0.0;
            $offsetY = 0.0;
            $parent = $cells[$cell['parent']] ?? null;
            if ($parent !== null && $parent['vertex']) {
                $parentAbs = $resolveVertex($cell['parent'], $stack);
                if ($parentAbs !== null) {
                    $offsetX = $parentAbs['x'];
                    $offsetY = $parentAbs['y'];
                }
            }
            unset($stack[$id]);
            $abs = [
                'x' => $offsetX + (float) ($geometry['x'] ?? 0.0),
                'y' => $offsetY + (float) ($geometry['y'] ?? 0.0),
                'w' => max(1.0, (float) ($geometry['width'] ?? 80.0)),
                'h' => max(1.0, (float) ($geometry['height'] ?? 40.0)),
                'cell' => $cell,
                'parentId' => $parent !== null && $parent['vertex'] ? $cell['parent'] : null,
            ];
            $resolved[$id] = $abs;
            return $abs;
        };

        $body = [];
        $minX = INF;
        $minY = INF;
        $maxX = -INF;
        $maxY = -INF;
        $extend = static function (float $x, float $y) use (&$minX, &$minY, &$maxX, &$maxY): void {
            $minX = min($minX, $x);
            $minY = min($minY, $y);
            $maxX = max($maxX, $x);
            $maxY = max($maxY, $y);
        };

        // Vertices first so edges can resolve source/target geometry.
        foreach ($cells as $id => $cell) {
            $id = (string) $id;
            if (!$cell['vertex']) {
                continue;
            }
            $abs = $resolveVertex($id);
            if ($abs === null) {
                continue;
            }
            $style = $cell['style'];
            $isGroup = (($style['shape'] ?? '') === 'group') || (($style['group'] ?? '') === '1') || (($style['container'] ?? '') === '1' && ($style['fillColor'] ?? '') === 'none' && ($style['strokeColor'] ?? '') === 'none');
            $isTextOnly = ($style['shape'] ?? '') === 'text' || array_key_exists('text', $style);
            $fill = self::color($style['fillColor'] ?? ($isGroup ? 'none' : '#ffffff'), '#ffffff');
            $stroke = self::color($style['strokeColor'] ?? '#333333', '#333333');
            $hasShape = !$isTextOnly && !($isGroup && $fill === 'none' && $stroke === 'none');
            if ($hasShape) {
                $shape = self::shape($style, $abs['w'], $abs['h']);
                $attrs = sprintf(
                    'fill="%s" stroke="%s" stroke-width="%s"%s%s',
                    self::esc($fill),
                    self::esc($stroke),
                    self::num(max(0.5, min(12.0, (float) ($style['strokeWidth'] ?? 1.0)))),
                    ($style['dashed'] ?? '') === '1' ? ' stroke-dasharray="6 4"' : '',
                    isset($style['opacity']) && is_numeric($style['opacity']) ? ' opacity="' . self::num(max(0, min(100, (float) $style['opacity'])) / 100) . '"' : ''
                );
                $body[] = sprintf('<g data-drawio-cell="%s">%s%s</g>', self::esc($id), $shape, self::labelSvg($cell['value'], $abs['x'], $abs['y'], $abs['w'], $abs['h'], $style));
            } else {
                $body[] = sprintf('<g data-drawio-cell="%s">%s</g>', self::esc($id), self::labelSvg($cell['value'], $abs['x'], $abs['y'], $abs['w'], $abs['h'], $style));
            }
            $extend($abs['x'], $abs['y']);
            $extend($abs['x'] + $abs['w'], $abs['y'] + $abs['h']);
        }

        // Edges after vertices.
        foreach ($cells as $id => $cell) {
            $id = (string) $id;
            if (!$cell['edge'] || !$cell['visible']) {
                continue;
            }
            $style = $cell['style'];
            $geometry = $cell['geometry'];
            $start = null;
            $end = null;
            $sourceAbs = $cell['source'] !== '' ? $resolveVertex($cell['source']) : null;
            $targetAbs = $cell['target'] !== '' ? $resolveVertex($cell['target']) : null;
            $sourcePoint = $geometry['sourcePoint'] ?? null;
            $targetPoint = $geometry['targetPoint'] ?? null;
            if ($sourceAbs !== null) {
                $towardX = $targetAbs !== null ? $targetAbs['x'] + $targetAbs['w'] / 2 : ($targetPoint['x'] ?? $sourceAbs['x'] + $sourceAbs['w']);
                $towardY = $targetAbs !== null ? $targetAbs['y'] + $targetAbs['h'] / 2 : ($targetPoint['y'] ?? $sourceAbs['y'] + $sourceAbs['h']);
                $start = self::anchor($sourceAbs, $towardX, $towardY, $style, 'exit');
            } elseif ($sourcePoint !== null) {
                $start = ['x' => (float) ($sourcePoint['x'] ?? 0.0), 'y' => (float) ($sourcePoint['y'] ?? 0.0)];
            }
            if ($targetAbs !== null) {
                $fromX = $start['x'] ?? ($sourceAbs !== null ? $sourceAbs['x'] + $sourceAbs['w'] / 2 : ($sourcePoint['x'] ?? $targetAbs['x']));
                $fromY = $start['y'] ?? ($sourceAbs !== null ? $sourceAbs['y'] + $sourceAbs['h'] / 2 : ($sourcePoint['y'] ?? $targetAbs['y']));
                $end = self::anchor($targetAbs, $fromX, $fromY, $style, 'entry');
            } elseif ($targetPoint !== null) {
                $end = ['x' => (float) ($targetPoint['x'] ?? 0.0), 'y' => (float) ($targetPoint['y'] ?? 0.0)];
            }
            if ($start === null && $end === null) {
                continue;
            }
            $start ??= $end;
            $end ??= $start;
            $points = [$start];
            foreach (($geometry['points'] ?? []) as $waypoint) {
                $points[] = ['x' => (float) ($waypoint['x'] ?? 0.0), 'y' => (float) ($waypoint['y'] ?? 0.0)];
            }
            $points[] = $end;
            if ($cell['source'] !== '' && $cell['source'] === $cell['target'] && $start['x'] === $end['x'] && $start['y'] === $end['y']) {
                $p = $start;
                $d = sprintf('M %s %s C %s %s, %s %s, %s %s C %s %s, %s %s, %s %s', self::num($p['x']), self::num($p['y']), self::num($p['x'] + 36), self::num($p['y'] - 36), self::num($p['x'] + 72), self::num($p['y'] - 18), self::num($p['x'] + 40), self::num($p['y']), self::num($p['x'] + 72), self::num($p['y'] + 22), self::num($p['x'] + 36), self::num($p['y'] + 34), self::num($p['x']), self::num($p['y']));
            } else {
                $segments = [];
                foreach ($points as $index => $point) {
                    $segments[] = ($index === 0 ? 'M ' : 'L ') . self::num($point['x']) . ' ' . self::num($point['y']);
                }
                $d = implode(' ', $segments);
            }
            $stroke = self::color($style['strokeColor'] ?? '#495057', '#495057');
            $endArrow = strtolower((string) ($style['endArrow'] ?? 'classic'));
            $startArrow = strtolower((string) ($style['startArrow'] ?? 'none'));
            $attrs = sprintf(
                'd="%s" fill="none" stroke="%s" stroke-width="%s" stroke-linejoin="round" stroke-linecap="round"%s%s%s',
                self::esc($d),
                self::esc($stroke),
                self::num(max(0.5, min(12.0, (float) ($style['strokeWidth'] ?? 1.0)))),
                ($style['dashed'] ?? '') === '1' ? ' stroke-dasharray="6 4"' : '',
                ($endArrow !== 'none' && $endArrow !== '') ? ' marker-end="url(#tt-drawio-arrow)"' : '',
                ($startArrow !== 'none' && $startArrow !== '') ? ' marker-start="url(#tt-drawio-arrow-start)"' : ''
            );
            $label = trim(self::cleanLabel($cell['value']));
            $labelSvg = '';
            if ($label !== '') {
                $mid = $points[(int) floor((count($points) - 1) / 2)];
                $next = $points[(int) min(count($points) - 1, ((int) floor((count($points) - 1) / 2)) + 1)];
                $lx = ($mid['x'] + $next['x']) / 2;
                $ly = ($mid['y'] + $next['y']) / 2 - 5;
                $fontSize = max(6, min(72, (int) ($style['fontSize'] ?? 11)));
                $color = self::color($style['fontColor'] ?? '#111111', '#111111');
                $labelSvg = sprintf('<text x="%s" y="%s" font-family="Arial, Helvetica, sans-serif" font-size="%d" fill="%s" text-anchor="middle">%s</text>', self::num($lx), self::num($ly), $fontSize, self::esc($color), self::esc($label));
            }
            $body[] = sprintf('<g data-drawio-edge="%s">%s%s</g>', self::esc($id), '<path ' . $attrs . '/>', $labelSvg);
            foreach ($points as $point) {
                $extend($point['x'], $point['y']);
            }
        }
        if ($body === [] || !is_finite($minX) || !is_finite($minY)) {
            throw new RuntimeException('The draw.io diagram does not contain any visible shapes or connectors.');
        }
        $padding = 16.0;
        $minX -= $padding;
        $minY -= $padding;
        $maxX += $padding;
        $maxY += $padding;
        $width = max(1.0, $maxX - $minX);
        $height = max(1.0, $maxY - $minY);
        if ($width > 20000 || $height > 20000) {
            throw new RuntimeException('The draw.io diagram dimensions are too large to render.');
        }
        $title = $diagramName !== '' ? $diagramName : 'draw.io diagram';
        $svg = sprintf(
            '<svg xmlns="http://www.w3.org/2000/svg" width="%d" height="%d" viewBox="%s %s %s %s" role="img" aria-label="%s">'
            . '<title>%s</title>'
            . '<defs>'
            . '<marker id="tt-drawio-arrow" viewBox="0 0 10 10" refX="9" refY="5" markerWidth="7" markerHeight="7" orient="auto-start-reverse"><path d="M 0 0 L 10 5 L 0 10 z" fill="#495057"/></marker>'
            . '<marker id="tt-drawio-arrow-start" viewBox="0 0 10 10" refX="1" refY="5" markerWidth="7" markerHeight="7" orient="auto-start-reverse"><path d="M 10 0 L 0 5 L 10 10 z" fill="#495057"/></marker>'
            . '</defs>'
            . '<rect x="%s" y="%s" width="%s" height="%s" fill="#ffffff"/>'
            . '%s</svg>',
            (int) ceil($width), (int) ceil($height),
            self::num($minX), self::num($minY), self::num($width), self::num($height),
            self::esc($title), self::esc($title),
            self::num($minX), self::num($minY), self::num($width), self::num($height),
            implode('', $body)
        );
        return [
            'svg' => $svg,
            'width' => (int) ceil($width),
            'height' => (int) ceil($height),
            'title' => $title,
            'diagramName' => $diagramName,
            'pageCount' => $parsed['pageCount'],
            'cellCount' => $cellCount,
            'warnings' => $warnings,
        ];
    }

    /** @return array{model:array<string,mixed>,diagramName:string,pageCount:int,warnings:string[]} */
    private static function parseDiagram(string $xml): array
    {
        $xml = trim($xml);
        if ($xml === '') {
            throw new RuntimeException('The draw.io diagram file is empty.');
        }
        if (preg_match('/<!DOCTYPE|<!ENTITY/i', $xml) === 1) {
            throw new RuntimeException('Document type and entity declarations are not allowed in draw.io diagrams.');
        }
        $root = self::parseXml($xml);
        $name = $root['name'];
        if ($name === 'mxgraphmodel') {
            return ['model' => $root, 'diagramName' => '', 'pageCount' => 1, 'warnings' => []];
        }
        if ($name === 'diagram') {
            $model = self::modelFromDiagram($root);
            return ['model' => $model, 'diagramName' => trim(self::attr($root, 'name')), 'pageCount' => 1, 'warnings' => []];
        }
        if ($name !== 'mxfile') {
            throw new RuntimeException('Expected an mxfile, diagram or mxGraphModel draw.io document.');
        }
        $diagrams = [];
        foreach ($root['children'] as $child) {
            if ($child['name'] === 'diagram') {
                $diagrams[] = $child;
            }
        }
        if ($diagrams === []) {
            $model = self::firstChildByName($root, 'mxgraphmodel');
            if ($model === null) {
                throw new RuntimeException('The mxfile does not contain a diagram.');
            }
            return ['model' => $model, 'diagramName' => '', 'pageCount' => 1, 'warnings' => []];
        }
        $pageCount = count($diagrams);
        $warnings = [];
        if ($pageCount > 1) {
            $warnings[] = sprintf('This file contains %d diagram pages; the first page is rendered.', $pageCount);
        }
        $first = $diagrams[0];
        $model = self::modelFromDiagram($first);
        return ['model' => $model, 'diagramName' => trim(self::attr($first, 'name')), 'pageCount' => $pageCount, 'warnings' => $warnings];
    }

    /** @param array<string,mixed> $diagram @return array<string,mixed> */
    private static function modelFromDiagram(array $diagram): array
    {
        $model = self::firstChildByName($diagram, 'mxgraphmodel');
        if ($model !== null) {
            return $model;
        }
        $text = trim((string) ($diagram['text'] ?? ''));
        if ($text === '') {
            throw new RuntimeException('The diagram page has no mxGraphModel content.');
        }
        $inner = $text;
        if ($inner[0] !== '<') {
            $decoded = rawurldecode($inner);
            $binary = base64_decode($decoded, true);
            if ($binary === false) {
                $binary = base64_decode($inner, true);
            }
            if ($binary === false || $binary === '') {
                throw new RuntimeException('The compressed draw.io diagram content is not valid base64.');
            }
            $inflated = @gzinflate($binary);
            if ($inflated === false) {
                $inflated = @gzuncompress($binary);
            }
            if (!is_string($inflated) || $inflated === '') {
                throw new RuntimeException('The compressed draw.io diagram content could not be decoded.');
            }
            $inner = $inflated;
        }
        if (preg_match('/<!DOCTYPE|<!ENTITY/i', $inner) === 1) {
            throw new RuntimeException('Document type and entity declarations are not allowed in draw.io diagrams.');
        }
        $innerRoot = self::parseXml($inner);
        if ($innerRoot['name'] === 'mxgraphmodel') {
            return $innerRoot;
        }
        $model = self::firstChildByName($innerRoot, 'mxgraphmodel');
        if ($model === null) {
            throw new RuntimeException('The decoded draw.io diagram does not contain an mxGraphModel.');
        }
        return $model;
    }

    /**
     * Minimal safe XML parser for draw.io documents (no DOM/SimpleXML extension
     * required). Rejects declarations/entities and validates tag nesting.
     *
     * @return array{name:string,attrs:array<string,string>,children:array<int,array<string,mixed>>,text:string}
     */
    private static function parseXml(string $xml): array
    {
        if (preg_match('/<!DOCTYPE|<!ENTITY/i', $xml) === 1) {
            throw new RuntimeException('Document type and entity declarations are not allowed in draw.io diagrams.');
        }
        $pos = 0;
        $length = strlen($xml);
        $root = null;
        $stack = [];
        while ($pos < $length) {
            $lt = strpos($xml, '<', $pos);
            if ($lt === false) {
                $text = substr($xml, $pos);
                self::appendXmlText($stack, $text);
                break;
            }
            if ($lt > $pos) {
                self::appendXmlText($stack, substr($xml, $pos, $lt - $pos));
            }
            $pos = $lt;
            if (substr($xml, $pos, 4) === '<!--') {
                $end = strpos($xml, '-->', $pos + 4);
                if ($end === false) {
                    throw new RuntimeException('Invalid draw.io XML: unclosed comment.');
                }
                $pos = $end + 3;
                continue;
            }
            if (substr($xml, $pos, 9) === '<![CDATA[') {
                $end = strpos($xml, ']]>', $pos + 9);
                if ($end === false) {
                    throw new RuntimeException('Invalid draw.io XML: unclosed CDATA section.');
                }
                if ($stack !== []) {
                    $stack[count($stack) - 1]['text'] .= substr($xml, $pos + 9, $end - ($pos + 9));
                }
                $pos = $end + 3;
                continue;
            }
            if (substr($xml, $pos, 2) === '<?') {
                $end = strpos($xml, '?>', $pos + 2);
                if ($end === false) {
                    throw new RuntimeException('Invalid draw.io XML: unclosed processing instruction.');
                }
                $pos = $end + 2;
                continue;
            }
            if (substr($xml, $pos, 2) === '<!') {
                throw new RuntimeException('XML declarations are not allowed in draw.io diagrams.');
            }
            $i = $pos + 1;
            $quote = null;
            while ($i < $length) {
                $ch = $xml[$i];
                if ($quote !== null) {
                    if ($ch === $quote) {
                        $quote = null;
                    }
                } elseif ($ch === '"' || $ch === "'") {
                    $quote = $ch;
                } elseif ($ch === '>') {
                    break;
                }
                $i++;
            }
            if ($i >= $length) {
                throw new RuntimeException('Invalid draw.io XML: unclosed tag.');
            }
            $tag = substr($xml, $pos + 1, $i - $pos - 1);
            $pos = $i + 1;
            $tag = trim($tag);
            if ($tag === '') {
                throw new RuntimeException('Invalid draw.io XML: empty tag.');
            }
            if ($tag[0] === '/') {
                $closing = strtolower(self::stripPrefix(trim(substr($tag, 1))));
                if ($stack === []) {
                    throw new RuntimeException('Invalid draw.io XML: unexpected closing tag.');
                }
                $top = array_pop($stack);
                if ($top['name'] !== $closing) {
                    throw new RuntimeException('Invalid draw.io XML: mismatched closing tag.');
                }
                if ($stack !== []) {
                    $stack[count($stack) - 1]['children'][] = $top;
                } else {
                    $root = $top;
                }
                continue;
            }
            $selfClosing = str_ends_with($tag, '/');
            if ($selfClosing) {
                $tag = rtrim(substr($tag, 0, -1));
            }
            if (preg_match('/^([A-Za-z_][A-Za-z0-9_.:-]*)(.*)$/s', $tag, $match) !== 1) {
                throw new RuntimeException('Invalid draw.io XML: malformed tag name.');
            }
            $name = strtolower(self::stripPrefix($match[1]));
            $attrs = self::parseAttributes($match[2]);
            $node = ['name' => $name, 'attrs' => $attrs, 'children' => [], 'text' => ''];
            if ($selfClosing) {
                if ($stack !== []) {
                    $stack[count($stack) - 1]['children'][] = $node;
                } elseif ($root === null) {
                    $root = $node;
                } else {
                    throw new RuntimeException('Invalid draw.io XML: multiple root elements.');
                }
            } else {
                $stack[] = $node;
            }
        }
        if ($stack !== []) {
            throw new RuntimeException('Invalid draw.io XML: unclosed element.');
        }
        if (!is_array($root)) {
            throw new RuntimeException('Invalid draw.io XML: no root element.');
        }
        return $root;
    }

    /** @param array<int,array<string,mixed>> $stack */
    private static function appendXmlText(array &$stack, string $text): void
    {
        if ($stack === [] || $text === '') {
            return;
        }
        $decoded = html_entity_decode($text, ENT_QUOTES | ENT_XML1, 'UTF-8');
        $stack[count($stack) - 1]['text'] .= $decoded;
    }

    private static function stripPrefix(string $name): string
    {
        $colon = strrpos($name, ':');
        return $colon === false ? $name : substr($name, $colon + 1);
    }

    /** @return array<string,string> */
    private static function parseAttributes(string $rest): array
    {
        $attrs = [];
        $rest = trim($rest);
        $offset = 0;
        $length = strlen($rest);
        while ($offset < $length) {
            if (preg_match('/\s+/A', $rest, $space, 0, $offset) === 1) {
                $offset += strlen($space[0]);
            }
            if ($offset >= $length) {
                break;
            }
            if (preg_match('/([A-Za-z_:][A-Za-z0-9_.:-]*)\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/A', $rest, $m, 0, $offset) !== 1) {
                throw new RuntimeException('Invalid draw.io XML: malformed attributes.');
            }
            $value = $m[2] !== '' || str_contains($m[0], '"') ? $m[2] : ($m[3] ?? '');
            $attrs[$m[1]] = html_entity_decode($value, ENT_QUOTES | ENT_XML1, 'UTF-8');
            $offset += strlen($m[0]);
        }
        return $attrs;
    }

    /** @param array<string,mixed>|null $node */
    private static function attr(?array $node, string $name): string
    {
        if ($node === null) {
            return '';
        }
        return (string) ($node['attrs'][$name] ?? '');
    }

    /** @param array<string,mixed> $node @return array<string,mixed>|null */
    private static function firstChildByName(array $node, string $name): ?array
    {
        $name = strtolower($name);
        foreach ($node['children'] as $child) {
            if (($child['name'] ?? '') === $name) {
                return $child;
            }
        }
        return null;
    }

    /** @param array<string,mixed> $cell @return array<string, mixed>|null */
    private static function geometry(array $cell): ?array
    {
        $geometry = self::firstChildByName($cell, 'mxgeometry');
        if ($geometry === null) {
            return null;
        }
        $out = [
            'x' => (float) (self::attr($geometry, 'x') !== '' ? self::attr($geometry, 'x') : 0),
            'y' => (float) (self::attr($geometry, 'y') !== '' ? self::attr($geometry, 'y') : 0),
            'width' => (float) (self::attr($geometry, 'width') !== '' ? self::attr($geometry, 'width') : 0),
            'height' => (float) (self::attr($geometry, 'height') !== '' ? self::attr($geometry, 'height') : 0),
            'points' => [],
        ];
        foreach ($geometry['children'] as $child) {
            $local = $child['name'];
            if ($local === 'mxpoint') {
                $as = self::attr($child, 'as');
                if ($as === 'sourcePoint') {
                    $out['sourcePoint'] = ['x' => (float) (self::attr($child, 'x') !== '' ? self::attr($child, 'x') : 0), 'y' => (float) (self::attr($child, 'y') !== '' ? self::attr($child, 'y') : 0)];
                } elseif ($as === 'targetPoint') {
                    $out['targetPoint'] = ['x' => (float) (self::attr($child, 'x') !== '' ? self::attr($child, 'x') : 0), 'y' => (float) (self::attr($child, 'y') !== '' ? self::attr($child, 'y') : 0)];
                }
            } elseif ($local === 'array' && strtolower(self::attr($child, 'as')) === 'points') {
                foreach ($child['children'] as $point) {
                    if ($point['name'] === 'mxpoint') {
                        $out['points'][] = ['x' => (float) (self::attr($point, 'x') !== '' ? self::attr($point, 'x') : 0), 'y' => (float) (self::attr($point, 'y') !== '' ? self::attr($point, 'y') : 0)];
                    }
                }
            }
        }
        return $out;
    }

    /** @return array<string, string> */
    private static function parseStyle(string $style): array
    {
        $out = [];
        foreach (explode(';', $style) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            if (str_contains($part, '=')) {
                [$key, $value] = explode('=', $part, 2);
                $key = trim($key);
                if ($key !== '') {
                    $out[$key] = trim($value);
                }
            } else {
                if (!isset($out['shape']) && in_array(strtolower($part), ['rhombus', 'ellipse', 'circle', 'triangle', 'cylinder', 'cylinder3', 'datastore', 'document', 'cloud', 'group', 'swimlane', 'actor', 'note', 'card', 'process'], true)) {
                    $out['shape'] = strtolower($part);
                }
                $out[$part] = '1';
            }
        }
        return $out;
    }

    /** @param array<string, mixed> $abs @param array<string, string> $style @return array{x:float,y:float} */
    private static function anchor(array $abs, float $towardX, float $towardY, array $style, string $prefix): array
    {
        $x = (float) $abs['x'];
        $y = (float) $abs['y'];
        $w = (float) $abs['w'];
        $h = (float) $abs['h'];
        $fractionX = $style[$prefix . 'X'] ?? null;
        $fractionY = $style[$prefix . 'Y'] ?? null;
        if ($fractionX !== null && $fractionY !== null && is_numeric($fractionX) && is_numeric($fractionY)) {
            return ['x' => $x + $w * max(0.0, min(1.0, (float) $fractionX)), 'y' => $y + $h * max(0.0, min(1.0, (float) $fractionY))];
        }
        $cx = $x + $w / 2;
        $cy = $y + $h / 2;
        $dx = $towardX - $cx;
        $dy = $towardY - $cy;
        if (abs($dx) < 0.001 && abs($dy) < 0.001) {
            return ['x' => $cx, 'y' => $cy];
        }
        $shape = strtolower((string) ($style['shape'] ?? ''));
        if ($shape === 'ellipse' || $shape === 'circle') {
            $rx = max(0.001, $w / 2);
            $ry = max(0.001, $h / 2);
            $denom = sqrt(($dx * $dx) / ($rx * $rx) + ($dy * $dy) / ($ry * $ry));
            $scale = $denom > 0 ? 1 / $denom : 0;
            return ['x' => $cx + $dx * $scale, 'y' => $cy + $dy * $scale];
        }
        $scale = 1 / max(abs($dx) / max(0.001, $w / 2), abs($dy) / max(0.001, $h / 2));
        return ['x' => $cx + $dx * $scale, 'y' => $cy + $dy * $scale];
    }

    /** @param array<string, string> $style */
    private static function shape(array $style, float $w, float $h): string
    {
        $shape = strtolower((string) ($style['shape'] ?? ''));
        $rounded = ($style['rounded'] ?? '') === '1';
        if ($shape === 'ellipse' || $shape === 'circle' || (int) ($style['ellipse'] ?? 0) === 1) {
            return sprintf('<ellipse cx="%s" cy="%s" rx="%s" ry="%s"/>', self::num($w / 2), self::num($h / 2), self::num($w / 2), self::num($h / 2));
        }
        if ($shape === 'rhombus') {
            return sprintf('<polygon points="%s,%s %s,%s %s,%s %s,%s"/>', self::num($w / 2), '0', self::num($w), self::num($h / 2), self::num($w / 2), self::num($h), '0', self::num($h / 2));
        }
        if ($shape === 'triangle') {
            return sprintf('<polygon points="%s,%s %s,%s %s,%s"/>', self::num($w / 2), '0', self::num($w), self::num($h), '0', self::num($h));
        }
        if ($shape === 'cylinder' || $shape === 'cylinder3' || $shape === 'datastore') {
            $ry = min(12.0, $h * 0.15);
            return sprintf('<path d="M 0 %s C 0 %s %s %s %s 0 C %s %s %s %s 0 %s L 0 %s C 0 %s %s %s %s %s C %s %s %s %s 0 %s Z"/>', self::num($ry), self::num(-$ry * 0.4), self::num($w), self::num(-$ry * 0.4), self::num($w), self::num($w), self::num($ry * 1.4), self::num($w), self::num($ry * 1.4), self::num($w), self::num($ry), self::num($h - $ry), self::num($h + $ry * 0.4), self::num($w), self::num($h + $ry * 0.4), self::num($w), self::num($h - $ry), self::num($w), self::num($h - $ry * 1.4), '0', self::num($h - $ry * 1.4), '0', self::num($h - $ry));
        }
        if ($shape === 'document') {
            return sprintf('<path d="M 0 0 L %s 0 L %s %s C %s %s %s %s %s %s L 0 %s Z"/>', self::num($w), self::num($w), self::num($h * 0.86), self::num($w * 0.78), self::num($h * 1.02), self::num($w * 0.22), self::num($h * 0.7), self::num($w * 0.22), self::num($h * 0.98), self::num($h));
        }
        if ($shape === 'cloud') {
            return sprintf('<ellipse cx="%s" cy="%s" rx="%s" ry="%s"/>', self::num($w / 2), self::num($h / 2), self::num($w / 2), self::num($h / 2));
        }
        if ($rounded) {
            $r = min(12.0, min($w, $h) * 0.18);
            return sprintf('<rect x="0" y="0" width="%s" height="%s" rx="%s" ry="%s"/>', self::num($w), self::num($h), self::num($r), self::num($r));
        }
        return sprintf('<rect x="0" y="0" width="%s" height="%s"/>', self::num($w), self::num($h));
    }

    /** @param array<string, string> $style */
    private static function labelSvg(mixed $value, float $x, float $y, float $w, float $h, array $style): string
    {
        $label = self::cleanLabel($value);
        if ($label === '') {
            return '';
        }
        $fontSize = max(6, min(72, (int) ($style['fontSize'] ?? 12)));
        $color = self::color($style['fontColor'] ?? '#111111', '#111111');
        $align = strtolower((string) ($style['align'] ?? 'center'));
        if ($align === 'left' || $align === 'start') {
            $startX = $x + 6;
            $anchor = 'start';
        } elseif ($align === 'right' || $align === 'end') {
            $startX = $x + $w - 6;
            $anchor = 'end';
        } else {
            $startX = $x + $w / 2;
            $anchor = 'middle';
        }
        $charsPerLine = max(4, (int) floor(max(8.0, $w - 12) / max(4.0, $fontSize * 0.56)));
        $lines = [];
        foreach (preg_split('/\n/', $label) ?: [] as $sourceLine) {
            $sourceLine = trim($sourceLine);
            if ($sourceLine === '') {
                $lines[] = '';
                continue;
            }
            $wrapped = wordwrap($sourceLine, $charsPerLine, "\n", true);
            foreach (explode("\n", $wrapped) as $part) {
                if (count($lines) < 40) {
                    $lines[] = $part;
                }
            }
        }
        if ($lines === []) {
            return '';
        }
        $lineHeight = $fontSize * 1.25;
        $vertical = strtolower((string) ($style['verticalAlign'] ?? 'middle'));
        if ($vertical === 'top') {
            $firstY = $y + $fontSize + 4;
        } elseif ($vertical === 'bottom') {
            $firstY = $y + $h - ($lineHeight * (count($lines) - 1)) - 4;
        } else {
            $firstY = $y + $h / 2 - ($lineHeight * (count($lines) - 1)) / 2 + $fontSize * 0.35;
        }
        $out = '';
        foreach ($lines as $index => $line) {
            $yy = $firstY + $index * $lineHeight;
            $out .= sprintf('<text x="%s" y="%s" font-family="Arial, Helvetica, sans-serif" font-size="%d" fill="%s" text-anchor="%s">%s</text>', self::num($startX), self::num($yy), $fontSize, self::esc($color), self::esc($anchor), self::esc($line));
        }
        return $out;
    }

    private static function cleanLabel(mixed $value): string
    {
        $text = (string) $value;
        if ($text === '') {
            return '';
        }
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/<\s*br\s*\/?\s*>/i', "\n", $text) ?? $text;
        $text = preg_replace('/<\s*\/\s*(div|p|li|tr)\s*>/i', "\n", $text) ?? $text;
        $text = strip_tags($text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = preg_replace("/[ \t]+\n/", "\n", $text) ?? $text;
        $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;
        $text = trim($text);
        return mb_substr($text, 0, 4000);
    }

    private static function color(string $value, string $fallback): string
    {
        $value = trim($value);
        if ($value === 'none') {
            return 'none';
        }
        if (preg_match('/^#[0-9a-fA-F]{3,8}$/', $value) === 1) {
            return $value;
        }
        if (preg_match('/^(rgb|rgba|hsl|hsla)\([0-9.,%\s]+\)$/i', $value) === 1) {
            return $value;
        }
        if (preg_match('/^[a-zA-Z]{3,20}$/', $value) === 1) {
            return strtolower($value);
        }
        return $fallback;
    }

    private static function num(float $value): string
    {
        $formatted = rtrim(rtrim(sprintf('%.2F', $value), '0'), '.');
        return $formatted === '' || $formatted === '-0' ? '0' : $formatted;
    }

    private static function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
