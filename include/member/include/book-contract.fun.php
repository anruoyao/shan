<?php

function book_contract_profile($uid)
{
    global $dsql;
    $uid = (int) $uid;
    if (!$uid) {
        return array();
    }
    $row = $dsql->one("select ucode,username,email,nickname,usermobile,qq,xingming,sign from ay_member where ucode=$uid limit 1", 1);
    return is_array($row) ? $row : array();
}

function book_contract_book($bookId)
{
    global $dsql;
    $bookId = (int) $bookId;
    if (!$bookId) {
        return array();
    }
    $row = $dsql->one("select id,title,uid,ucode,status,gtype,subscode,ico,description from ay_content where id=$bookId limit 1", 1);
    return is_array($row) ? $row : array();
}

function book_contract_profile_missing($profile)
{
    $fields = array(
        'xingming' => '真实姓名',
        'nickname' => '笔名',
        'usermobile' => '手机号',
        'qq' => 'QQ号',
        'username' => '账号名'
    );
    $missing = array();
    foreach ($fields as $field => $label) {
        if (trim((string) ($profile[$field] ?? '')) === '') {
            $missing[] = $label;
        }
    }
    return $missing;
}

function book_contract_profile_required_missing($profile)
{
    $missing = book_contract_profile_missing($profile);
    $email = trim((string) ($profile['email'] ?? ''));
    if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        $missing[] = '邮箱';
    }
    return $missing;
}

function book_contract_snapshot($book, $profile, $contractNo, $date, $legacy = false)
{
    $missing = book_contract_profile_missing($profile);
    $manual = '【请人工填写】';
    $value = function ($field) use ($profile, $manual) {
        $text = trim((string) ($profile[$field] ?? ''));
        return $text !== '' ? $text : $manual;
    };
    return array(
        'contract_no' => (string) $contractNo,
        'contract_date' => (string) $date,
        'book_id' => (string) ((int) ($book['id'] ?? 0)),
        'book_title' => trim((string) ($book['title'] ?? '')),
        'author_name' => $value('xingming'),
        'pen_name' => $value('nickname'),
        'mobile' => $value('usermobile'),
        'qq' => $value('qq'),
        'username' => $value('username'),
        'missing_fields' => $missing,
        'legacy' => (bool) $legacy
    );
}

function book_contract_template_path()
{
    return ROOT_PATH . '/include/member/contracts/template.docx';
}

function book_contract_preview_images($zip)
{
    $relationshipText = $zip->getFromName('word/_rels/document.xml.rels');
    if (!is_string($relationshipText)) {
        return array();
    }
    $relationships = @simplexml_load_string($relationshipText, 'SimpleXMLElement', LIBXML_NONET);
    if (!($relationships instanceof SimpleXMLElement)) {
        return array();
    }
    $relationshipNamespace = 'http://schemas.openxmlformats.org/package/2006/relationships';
    $relationships->registerXPathNamespace('rel', $relationshipNamespace);
    $images = array();
    foreach ((array) $relationships->xpath('//rel:Relationship') as $relationship) {
        $attributes = $relationship->attributes();
        $id = (string) ($attributes['Id'] ?? '');
        $type = (string) ($attributes['Type'] ?? '');
        $target = (string) ($attributes['Target'] ?? '');
        $targetMode = (string) ($attributes['TargetMode'] ?? '');
        if (!$id || substr($type, -6) !== '/image' || $targetMode === 'External') {
            continue;
        }
        $target = ltrim(str_replace('\\', '/', $target), '/');
        if (strpos($target, 'word/') !== 0) {
            $target = 'word/' . $target;
        }
        if (!preg_match('~^word/media/[A-Za-z0-9._-]+\.(png|jpe?g|gif)$~i', $target, $extensionMatch)) {
            continue;
        }
        $imageData = $zip->getFromName($target);
        if (!is_string($imageData) || strlen($imageData) > 2097152) {
            continue;
        }
        $extension = strtolower($extensionMatch[1]);
        $mime = $extension === 'jpg' ? 'jpeg' : $extension;
        $images[$id] = 'data:image/' . $mime . ';base64,' . base64_encode($imageData);
    }
    return $images;
}

function book_contract_preview_style_map($styleText, $namespace)
{
    $xml = @simplexml_load_string($styleText, 'SimpleXMLElement', LIBXML_NONET);
    if (!($xml instanceof SimpleXMLElement)) {
        return array();
    }
    $xml->registerXPathNamespace('w', $namespace);
    $styles = array();
    foreach ((array) $xml->xpath('//w:style') as $style) {
        $attributes = $style->attributes($namespace);
        $styleId = (string) ($attributes['styleId'] ?? '');
        if ($styleId === '') {
            continue;
        }
        $style->registerXPathNamespace('w', $namespace);
        $paragraphProperties = $style->xpath('./w:pPr');
        $runProperties = $style->xpath('./w:rPr');
        $styles[$styleId] = array(
            'paragraph' => isset($paragraphProperties[0]) ? $paragraphProperties[0] : null,
            'run' => isset($runProperties[0]) ? $runProperties[0] : null
        );
    }
    return $styles;
}

function book_contract_twips_to_points($value)
{
    return is_numeric($value) ? rtrim(rtrim(number_format((float) $value / 20, 3, '.', ''), '0'), '.') . 'pt' : '';
}

function book_contract_preview_paragraph_styles($properties, $namespace)
{
    $styles = array();
    if (!($properties instanceof SimpleXMLElement)) {
        return $styles;
    }
    $properties->registerXPathNamespace('w', $namespace);
    $alignment = $properties->xpath('./w:jc');
    if (isset($alignment[0])) {
        $value = book_contract_xml_attribute($alignment[0], 'val', $namespace);
        if (in_array($value, array('left', 'center', 'right', 'both', 'distribute', 'start', 'end'), true)) {
            $styles['text-align'] = in_array($value, array('both', 'distribute'), true) ? 'justify' : ($value === 'start' ? 'left' : ($value === 'end' ? 'right' : $value));
        }
    }
    $spacing = $properties->xpath('./w:spacing');
    if (isset($spacing[0])) {
        $before = book_contract_xml_attribute($spacing[0], 'before', $namespace);
        $after = book_contract_xml_attribute($spacing[0], 'after', $namespace);
        $line = book_contract_xml_attribute($spacing[0], 'line', $namespace);
        $lineRule = book_contract_xml_attribute($spacing[0], 'lineRule', $namespace);
        if ($before !== '') {
            $styles['margin-top'] = book_contract_twips_to_points($before);
        }
        if ($after !== '') {
            $styles['margin-bottom'] = book_contract_twips_to_points($after);
        }
        if ($line !== '' && is_numeric($line)) {
            $styles['line-height'] = $lineRule === 'auto'
                ? rtrim(rtrim(number_format((float) $line / 240, 3, '.', ''), '0'), '.')
                : book_contract_twips_to_points($line);
        }
    }
    $indent = $properties->xpath('./w:ind');
    if (isset($indent[0])) {
        foreach (array('left' => 'margin-left', 'right' => 'margin-right') as $attribute => $property) {
            $value = book_contract_xml_attribute($indent[0], $attribute, $namespace);
            if ($value !== '') {
                $styles[$property] = book_contract_twips_to_points($value);
            }
        }
        $firstLine = book_contract_xml_attribute($indent[0], 'firstLine', $namespace);
        $hanging = book_contract_xml_attribute($indent[0], 'hanging', $namespace);
        $firstLineChars = book_contract_xml_attribute($indent[0], 'firstLineChars', $namespace);
        $hangingChars = book_contract_xml_attribute($indent[0], 'hangingChars', $namespace);
        if ($firstLine !== '') {
            $styles['text-indent'] = book_contract_twips_to_points($firstLine);
        } elseif ($hanging !== '') {
            $styles['text-indent'] = '-' . book_contract_twips_to_points($hanging);
        } elseif ($firstLineChars !== '' && is_numeric($firstLineChars)) {
            $styles['text-indent'] = rtrim(rtrim(number_format((float) $firstLineChars / 100, 2, '.', ''), '0'), '.') . 'em';
        } elseif ($hangingChars !== '' && is_numeric($hangingChars)) {
            $styles['text-indent'] = '-' . rtrim(rtrim(number_format((float) $hangingChars / 100, 2, '.', ''), '0'), '.') . 'em';
        }
    }
    return $styles;
}

function book_contract_preview_run_styles($properties, $namespace)
{
    $styles = array();
    if (!($properties instanceof SimpleXMLElement)) {
        return $styles;
    }
    $properties->registerXPathNamespace('w', $namespace);
    foreach (array('b' => 'font-weight', 'i' => 'font-style', 'u' => 'text-decoration') as $tag => $property) {
        $nodes = $properties->xpath('./w:' . $tag);
        if (!isset($nodes[0])) {
            continue;
        }
        $value = strtolower(book_contract_xml_attribute($nodes[0], 'val', $namespace));
        $enabled = !in_array($value, array('0', 'false', 'off', 'none', 'no'), true);
        $styles[$property] = $property === 'font-weight'
            ? ($enabled ? '700' : 'normal')
            : ($property === 'font-style' ? ($enabled ? 'italic' : 'normal') : ($enabled ? 'underline' : 'none'));
    }
    $colors = $properties->xpath('./w:color');
    $color = isset($colors[0]) ? book_contract_xml_attribute($colors[0], 'val', $namespace) : '';
    if ($color !== '' && preg_match('/^[0-9a-f]{6}$/i', $color)) {
        $styles['color'] = '#' . strtoupper($color);
    }
    $sizes = $properties->xpath('./w:sz');
    $size = isset($sizes[0]) ? book_contract_xml_attribute($sizes[0], 'val', $namespace) : '';
    if ($size !== '' && is_numeric($size)) {
        $styles['font-size'] = rtrim(rtrim(number_format((float) $size / 2, 2, '.', ''), '0'), '.') . 'pt';
    }
    $fonts = $properties->xpath('./w:rFonts');
    if (isset($fonts[0])) {
        $font = book_contract_xml_attribute($fonts[0], 'eastAsia', $namespace);
        if ($font === '') {
            $font = book_contract_xml_attribute($fonts[0], 'ascii', $namespace);
        }
        if ($font !== '' && preg_match('/^[\p{Han}A-Za-z0-9 _-]+$/u', $font)) {
            $styles['font-family'] = '"' . $font . '","Songti SC",SimSun,serif';
        }
    }
    return $styles;
}

function book_contract_preview_style_attribute($styles)
{
    $declarations = array();
    foreach ($styles as $property => $value) {
        if ($value !== '') {
            $declarations[] = $property . ':' . $value;
        }
    }
    return $declarations ? ' style="' . htmlspecialchars(implode(';', $declarations), ENT_QUOTES, 'UTF-8') . '"' : '';
}

function book_contract_render_drawing($drawing, $images, $namespace)
{
    $drawing->registerXPathNamespace('wp', 'http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing');
    $drawing->registerXPathNamespace('a', 'http://schemas.openxmlformats.org/drawingml/2006/main');
    $drawing->registerXPathNamespace('r', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships');
    $blips = $drawing->xpath('.//a:blip');
    if (!isset($blips[0])) {
        return '';
    }
    $relationshipId = book_contract_xml_attribute($blips[0], 'embed', 'http://schemas.openxmlformats.org/officeDocument/2006/relationships');
    if (!isset($images[$relationshipId])) {
        return '';
    }
    $containers = $drawing->xpath('./wp:anchor | ./wp:inline');
    $container = isset($containers[0]) ? $containers[0] : null;
    $isAnchor = $container instanceof SimpleXMLElement && $container->getName() === 'anchor';
    $styles = array();
    if ($container instanceof SimpleXMLElement) {
        $container->registerXPathNamespace('wp', 'http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing');
        $extent = $container->xpath('./wp:extent');
        if (isset($extent[0])) {
            $width = book_contract_xml_attribute_unqualified($extent[0], 'cx');
            $height = book_contract_xml_attribute_unqualified($extent[0], 'cy');
            if (is_numeric($width) && is_numeric($height)) {
                $styles['width'] = rtrim(rtrim(number_format((float) $width / 36000, 3, '.', ''), '0'), '.') . 'mm';
                $styles['height'] = rtrim(rtrim(number_format((float) $height / 36000, 3, '.', ''), '0'), '.') . 'mm';
            }
        }
        if ($isAnchor) {
            $styles['position'] = 'absolute';
            $styles['z-index'] = '2';
            foreach (array('H' => 'left', 'V' => 'top') as $axis => $property) {
                $position = $container->xpath('./wp:position' . $axis);
                $offset = isset($position[0]) ? $position[0]->xpath('./wp:posOffset') : array();
                if (isset($offset[0]) && is_numeric((string) $offset[0])) {
                    $styles[$property] = rtrim(rtrim(number_format((float) $offset[0] / 36000, 3, '.', ''), '0'), '.') . 'mm';
                }
            }
        } else {
            $styles['vertical-align'] = 'middle';
        }
    }
    return '<img class="contract-image' . ($isAnchor ? ' contract-image--anchor' : '') . '" src="'
        . htmlspecialchars($images[$relationshipId], ENT_QUOTES, 'UTF-8')
        . '" alt="合同图片"' . book_contract_preview_style_attribute($styles) . '>';
}

function book_contract_replace_red_fields($xmlText, $snapshot)
{
    $namespace = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    $xml = @simplexml_load_string($xmlText, 'SimpleXMLElement', LIBXML_NONET);
    if (!($xml instanceof SimpleXMLElement)) {
        return false;
    }
    $xml->registerXPathNamespace('w', $namespace);
    $replacements = array(
        '【显示合同生成的日期】' => $snapshot['contract_date'],
        '【显示作品id-年月日，例如8721-20261215】' => $snapshot['contract_no'],
        '【显示作者填写的真实姓名】' => $snapshot['author_name'],
        '【显示作者笔名】' => $snapshot['pen_name'],
        '【显示作者后台填写的手机号】' => $snapshot['mobile'],
        '【显示作者后台填写的QQ号】' => $snapshot['qq'],
        '【显示作者填写的QQ号】' => $snapshot['qq'],
        '【显示作者使用账号的账号名】' => $snapshot['username'],
        '【显示书名】' => $snapshot['book_title'],
        '【显示作品id】' => $snapshot['book_id'],
        '【显示作者姓名】' => $snapshot['author_name'],
        '【显示时间】' => $snapshot['contract_date'],
        '【显示作品名称】' => $snapshot['book_title']
    );
    $paragraphs = $xml->xpath('//w:p');
    foreach ((array) $paragraphs as $paragraph) {
        $paragraph->registerXPathNamespace('w', $namespace);
        $paragraphText = '';
        foreach ((array) $paragraph->xpath('.//w:t') as $textNode) {
            $paragraphText .= (string) $textNode;
        }
        $isAuthorSignature = strpos($paragraphText, '授权人（本人签字）') !== false;
        $runs = $paragraph->xpath('./w:r');
        $count = count((array) $runs);
        for ($i = 0; $i < $count; $i++) {
            if (!book_contract_is_red_run($runs[$i], $namespace)) {
                continue;
            }
            $group = array($runs[$i]);
            $combined = book_contract_run_text($runs[$i], $namespace);
            $j = $i + 1;
            while ($j < $count && book_contract_is_red_run($runs[$j], $namespace)) {
                $group[] = $runs[$j];
                $combined .= book_contract_run_text($runs[$j], $namespace);
                $j++;
            }
            foreach ($replacements as $placeholder => $replacement) {
                if (strpos($combined, $placeholder) !== false) {
                    if ($isAuthorSignature && $placeholder === '【显示作者笔名】') {
                        $replacement = $snapshot['author_name'];
                    }
                    $rendered = str_replace($placeholder, (string) $replacement, $combined);
                    book_contract_set_red_group_text($group, $rendered, $namespace);
                    break;
                }
            }
            $i = $j - 1;
        }
    }
    return $xml->asXML();
}

function book_contract_is_red_run($run, $namespace)
{
    $run->registerXPathNamespace('w', $namespace);
    $colors = $run->xpath('./w:rPr/w:color');
    return isset($colors[0]) && strtoupper(book_contract_xml_attribute($colors[0], 'val', $namespace)) === 'FF0000';
}

function book_contract_xml_attribute($node, $name, $namespace)
{
    $attributes = $node->attributes($namespace);
    return isset($attributes[$name]) ? (string) $attributes[$name] : '';
}

function book_contract_xml_attribute_unqualified($node, $name)
{
    $attributes = $node->attributes();
    return isset($attributes[$name]) ? (string) $attributes[$name] : '';
}

function book_contract_run_text($run, $namespace)
{
    $run->registerXPathNamespace('w', $namespace);
    $texts = $run->xpath('.//w:t');
    $value = '';
    foreach ((array) $texts as $text) {
        $value .= (string) $text;
    }
    return $value;
}

function book_contract_set_red_group_text($runs, $value, $namespace)
{
    $first = true;
    foreach ($runs as $run) {
        $run->registerXPathNamespace('w', $namespace);
        $colors = $run->xpath('./w:rPr/w:color');
        if (isset($colors[0])) {
            $colorAttributes = $colors[0]->attributes($namespace);
            $colorAttributes['val'] = '000000';
        }
        $texts = $run->xpath('.//w:t');
        foreach ((array) $texts as $text) {
            $textValue = $first ? (string) $value : '';
            $text[0] = $textValue;
            if ($first && preg_match('/^\s|\s$/u', $textValue)) {
                $xmlAttributes = $text->attributes('http://www.w3.org/XML/1998/namespace');
                if (isset($xmlAttributes['space'])) {
                    $xmlAttributes['space'] = 'preserve';
                } else {
                    $text->addAttribute('xml:space', 'preserve', 'http://www.w3.org/XML/1998/namespace');
                }
            }
            $first = false;
        }
    }
}

function book_contract_render_paragraph($paragraph, $namespace, $images, $styleMap, $isAnnex = false)
{
    $paragraph->registerXPathNamespace('w', $namespace);
    $paragraphText = '';
    foreach ((array) $paragraph->xpath('.//w:t') as $textNode) {
        $paragraphText .= (string) $textNode;
    }
    $isPrimaryParty = preg_match('/^\s*甲方[：:]/u', $paragraphText) === 1;
    $isSecondaryParty = preg_match('/^\s*(?:乙方[：:]|法定代表人[：:]|统一社会信用代码[：:]|地址[：:]|联系电话[：:])/u', $paragraphText) === 1;
    $isSignatureLabels = strpos($paragraphText, '甲方签字') !== false
        && strpos($paragraphText, '乙方盖章') !== false;
    $isAuthorizationSignature = strpos($paragraphText, '授权人（本人签字）') !== false;
    $paragraphStyleId = '';
    $styleNodes = $paragraph->xpath('./w:pPr/w:pStyle');
    if (isset($styleNodes[0])) {
        $paragraphStyleId = book_contract_xml_attribute($styleNodes[0], 'val', $namespace);
    }
    $styleDefaults = isset($styleMap[$paragraphStyleId]) ? $styleMap[$paragraphStyleId] : array();
    $paragraphStyles = array('text-align' => 'justify');
    if (isset($styleDefaults['paragraph'])) {
        $paragraphStyles = array_merge($paragraphStyles, book_contract_preview_paragraph_styles($styleDefaults['paragraph'], $namespace));
    }
    $paragraphProperties = $paragraph->xpath('./w:pPr');
    $keepWithNext = preg_match('/^\s*[一二三四五六七八]+、/u', $paragraphText) === 1
        || preg_match('/^\s*附件\s*\d+\s*[：:]/u', $paragraphText) === 1;
    foreach (array($styleDefaults['paragraph'] ?? null, $paragraphProperties[0] ?? null) as $properties) {
        if (!($properties instanceof SimpleXMLElement)) {
            continue;
        }
        $properties->registerXPathNamespace('w', $namespace);
        $keepNextNodes = $properties->xpath('./w:keepNext');
        if (isset($keepNextNodes[0])) {
            $keepNextValue = strtolower(book_contract_xml_attribute($keepNextNodes[0], 'val', $namespace));
            if (!in_array($keepNextValue, array('0', 'false', 'off', 'no'), true)) {
                $keepWithNext = true;
            }
        }
    }
    if (isset($paragraphProperties[0])) {
        $paragraphStyles = array_merge($paragraphStyles, book_contract_preview_paragraph_styles($paragraphProperties[0], $namespace));
        $paragraphRunProperties = $paragraphProperties[0]->xpath('./w:rPr');
        if (isset($paragraphRunProperties[0])) {
            $paragraphStyles = array_merge($paragraphStyles, book_contract_preview_run_styles($paragraphRunProperties[0], $namespace));
        }
    }
    $isAuthorizationSignatureDate = preg_match('/^\s*\d{4}-\d{2}-\d{2}\s*$/u', $paragraphText) === 1
        && ($paragraphStyles['text-align'] ?? '') === 'right';
    $pageBreakBefore = isset($paragraphProperties[0]) && count($paragraphProperties[0]->xpath('./w:pageBreakBefore')) > 0;
    $runs = $paragraph->xpath('.//w:r');
    $content = '';
    $stripPartyLeadingWhitespace = $isPrimaryParty || $isSecondaryParty;
    $isAuthorSignature = false;
    foreach ((array) $runs as $run) {
        $run->registerXPathNamespace('w', $namespace);
        $properties = $run->xpath('./w:rPr');
        $runStyles = isset($properties[0])
            ? book_contract_preview_run_styles($properties[0], $namespace)
            : array();
        if (($runStyles['font-size'] ?? '') === '16pt') {
            $isAuthorSignature = true;
        }
        $parts = $run->children($namespace);
        $runContent = '';
        foreach ($parts as $name => $part) {
            if ($name === 't') {
                $textValue = (string) $part;
                if ($stripPartyLeadingWhitespace) {
                    $textValue = preg_replace('/^[\s　]+/u', '', $textValue);
                    if ($textValue !== '') {
                        $stripPartyLeadingWhitespace = false;
                    }
                }
                $runContent .= htmlspecialchars($textValue, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            } elseif ($name === 'tab') {
                $runContent .= '&#9;';
            } elseif ($name === 'br') {
                $breakType = book_contract_xml_attribute($part, 'type', $namespace);
                $runContent .= $breakType === 'page'
                    ? '<span class="contract-page-break" aria-hidden="true"></span>'
                    : '<br>';
            } elseif ($name === 'drawing') {
                $runContent .= book_contract_render_drawing($part, $images, $namespace);
            }
        }
        if ($runStyles && $runContent !== '') {
            $runContent = '<span' . book_contract_preview_style_attribute($runStyles) . '>' . $runContent . '</span>';
        }
        $content .= $runContent;
    }
    if ($isAuthorizationSignature) {
        $signatureName = trim(str_replace('授权人（本人签字）', '', $paragraphText));
        $signatureName = preg_replace('/\s+/u', ' ', $signatureName);
        $content = '<span class="contract-final-signature__label">授权人（本人签字）</span><br>'
            . '<span class="contract-final-signature__name">'
            . htmlspecialchars($signatureName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
            . '</span>';
    } elseif ($isAuthorizationSignatureDate) {
        $content = '<span class="contract-final-signature__date">'
            . htmlspecialchars(trim($paragraphText), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
            . '</span>';
    } elseif ($isSignatureLabels) {
        $content = '<span>甲方签字:</span><span>乙方盖章:</span>';
    }
    $breakAttribute = $pageBreakBefore ? ' data-contract-page-break-before="1"' : '';
    $paragraphClasses = array();
    if ($isPrimaryParty) {
        $paragraphClasses[] = 'contract-party-primary';
    }
    if ($isSecondaryParty) {
        $paragraphClasses[] = 'contract-party-secondary';
    }
    if ($isSignatureLabels) {
        $paragraphClasses[] = 'contract-signature-labels';
    }
    if ($isAuthorizationSignature) {
        $paragraphClasses[] = 'contract-final-signature';
        $keepWithNext = true;
    }
    if ($isAuthorizationSignatureDate) {
        $paragraphClasses[] = 'contract-final-signature-date';
    }
    if ($isAnnex) {
        $paragraphClasses[] = 'contract-annex';
    }
    if ($isAuthorSignature) {
        $paragraphClasses[] = 'contract-author-signature';
    }
    if ($isSignatureLabels || $isAuthorSignature) {
        $keepWithNext = true;
    }
    if (strpos($content, 'contract-image--anchor') !== false) {
        $paragraphClasses[] = 'contract-signature-date';
    }
    $classAttribute = $paragraphClasses
        ? ' class="' . implode(' ', $paragraphClasses) . '"'
        : '';
    $keepWithNextAttribute = $keepWithNext ? ' data-contract-keep-with-next="1"' : '';
    if ($content === '' || (strpos($content, 'contract-image--anchor') !== false && trim(strip_tags($content)) === '')) {
        $content = '&#8203;' . $content;
    }
    return '<p' . $breakAttribute . $classAttribute . $keepWithNextAttribute . book_contract_preview_style_attribute($paragraphStyles) . '>' . $content . '</p>';
}

function book_contract_render_table($table, $namespace, $images, $styleMap, $isAnnex = false)
{
    $table->registerXPathNamespace('w', $namespace);
    $rows = $table->xpath('./w:tr');
    $html = '<table class="contract-table">';
    foreach ((array) $rows as $row) {
        $row->registerXPathNamespace('w', $namespace);
        $cells = $row->xpath('./w:tc');
        $html .= '<tr>';
        foreach ((array) $cells as $cell) {
            $cell->registerXPathNamespace('w', $namespace);
            $html .= '<td>';
            foreach ((array) $cell->xpath('./w:p') as $paragraph) {
                $html .= book_contract_render_paragraph($paragraph, $namespace, $images, $styleMap, $isAnnex);
            }
            $html .= '</td>';
        }
        $html .= '</tr>';
    }
    return $html . '</table>';
}

function book_contract_preview_measure($twips, $fallback)
{
    $value = is_numeric($twips) ? (float) $twips : $fallback;
    return rtrim(rtrim(number_format($value * 25.4 / 1440, 3, '.', ''), '0'), '.');
}

function book_contract_preview_pagination_script()
{
    return <<<'HTML'
<script>
(function(){
    function alignStamp(root){
        var pages = root.querySelectorAll('.aw-contract-page');
        for(var i = 0; i < pages.length; i++){
            var labels = pages[i].querySelector('.contract-signature-labels');
            var stamp = pages[i].querySelector('.contract-image--anchor');
            if(!labels || !stamp){
                continue;
            }
            var pageRect = pages[i].getBoundingClientRect();
            var labelsRect = labels.getBoundingClientRect();
            var pageScale = pageRect.height / pages[i].offsetHeight || 1;
            stamp.style.top = ((labelsRect.bottom - pageRect.top) / pageScale) + 'px';
        }
    }
    function isBlank(block){
        if(block.querySelector && block.querySelector('.contract-page-break, img, table')){
            return false;
        }
        return (block.textContent || '').replace(/\u200b/g, '').trim() === '';
    }
    function hasPageBreak(block){
        return !!(block.querySelector && block.querySelector('.contract-page-break'));
    }
    function layout(root){
        if(root.getAttribute('data-contract-paginated')) return;
        var flow = root.querySelector('.aw-contract-flow');
        if(!flow) return;
        var blocks = Array.prototype.slice.call(flow.children);
        var mobile = window.matchMedia && window.matchMedia('(max-width:700px)').matches;
        var page = null;
        var content = null;
        function makePage(){
            page = document.createElement('article');
            page.className = 'aw-contract-page';
            content = document.createElement('div');
            content.className = 'aw-contract-page__content';
            page.appendChild(content);
            root.insertBefore(page, flow);
        }
        makePage();
        for(var i = 0; i < blocks.length; i++){
            var block = blocks[i];
            if(!mobile && block.getAttribute('data-contract-page-break-before') === '1' && content.children.length){
                makePage();
            }
            var group = [block];
            var keepWithNext = block.getAttribute('data-contract-keep-with-next') === '1';
            while(keepWithNext && i + 1 < blocks.length){
                var next = blocks[i + 1];
                if(next.getAttribute('data-contract-page-break-before') === '1'){
                    break;
                }
                group.push(next);
                i++;
                keepWithNext = next.getAttribute('data-contract-keep-with-next') === '1' || isBlank(next);
            }
            var existingCount = content.children.length;
            for(var j = 0; j < group.length; j++){
                content.appendChild(group[j]);
            }
            if(!mobile && group.some(hasPageBreak)){
                makePage();
                continue;
            }
            if(!mobile && existingCount > 0 && content.scrollHeight > content.clientHeight + 2){
                for(var k = group.length - 1; k >= 0; k--){
                    content.removeChild(group[k]);
                }
                makePage();
                for(var n = 0; n < group.length; n++){
                    content.appendChild(group[n]);
                }
            }
        }
        if(mobile){
            root.classList.add('aw-contract-pages--mobile');
            page.style.height = 'auto';
            content.style.height = 'auto';
        }
        flow.parentNode.removeChild(flow);
        root.setAttribute('data-contract-paginated', '1');
        if(!mobile){
            alignStamp(root);
        }
    }
    function start(){
        var roots = document.querySelectorAll('.aw-contract-pages');
        for(var i = 0; i < roots.length; i++){
            layout(roots[i]);
        }
    }
    if(document.fonts && document.fonts.ready){
        document.fonts.ready.then(start);
    }else{
        start();
    }
})();
</script>
HTML;
}

function book_contract_preview_html($snapshot)
{
    $template = book_contract_template_path();
    if (!is_file($template) || !class_exists('ZipArchive')) {
        return '';
    }
    $zip = new ZipArchive();
    if ($zip->open($template) !== true) {
        return '';
    }
    $xmlText = $zip->getFromName('word/document.xml');
    $styleText = $zip->getFromName('word/styles.xml');
    $images = book_contract_preview_images($zip);
    $zip->close();
    if (!is_string($xmlText)) {
        return '';
    }
    $xmlText = book_contract_replace_red_fields($xmlText, $snapshot);
    if (!is_string($xmlText)) {
        return '';
    }
    $namespace = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    $xml = @simplexml_load_string($xmlText, 'SimpleXMLElement', LIBXML_NONET);
    if (!($xml instanceof SimpleXMLElement)) {
        return '';
    }
    $xml->registerXPathNamespace('w', $namespace);
    $bodies = $xml->xpath('//w:body');
    if (!isset($bodies[0])) {
        return '';
    }
    $styleMap = is_string($styleText) ? book_contract_preview_style_map($styleText, $namespace) : array();
    $pageWidth = 210;
    $pageHeight = 297;
    $marginTop = 25.4;
    $marginRight = 31.75;
    $marginBottom = 25.4;
    $marginLeft = 31.75;
    $pageSizes = $bodies[0]->xpath('./w:sectPr/w:pgSz');
    $pageMargins = $bodies[0]->xpath('./w:sectPr/w:pgMar');
    if (isset($pageSizes[0])) {
        $pageWidth = (float) book_contract_preview_measure(book_contract_xml_attribute($pageSizes[0], 'w', $namespace), 11906);
        $pageHeight = (float) book_contract_preview_measure(book_contract_xml_attribute($pageSizes[0], 'h', $namespace), 16838);
    }
    if (isset($pageMargins[0])) {
        $marginTop = (float) book_contract_preview_measure(book_contract_xml_attribute($pageMargins[0], 'top', $namespace), 1440);
        $marginRight = (float) book_contract_preview_measure(book_contract_xml_attribute($pageMargins[0], 'right', $namespace), 1800);
        $marginBottom = (float) book_contract_preview_measure(book_contract_xml_attribute($pageMargins[0], 'bottom', $namespace), 1440);
        $marginLeft = (float) book_contract_preview_measure(book_contract_xml_attribute($pageMargins[0], 'left', $namespace), 1800);
    }
    $contentWidth = max(20, $pageWidth - $marginLeft - $marginRight);
    $contentHeight = max(20, $pageHeight - $marginTop - $marginBottom);
    $html = '<div class="aw-contract-pages"><div class="aw-contract-flow">';
    $isAnnex = false;
    foreach ($bodies[0]->children($namespace) as $name => $child) {
        if ($name === 'p') {
            $child->registerXPathNamespace('w', $namespace);
            $textNodes = $child->xpath('.//w:t');
            $paragraphText = '';
            foreach ((array) $textNodes as $textNode) {
                $paragraphText .= (string) $textNode;
            }
            if (preg_match('/^\s*附件\s*1\s*[：:]\s*作品授权及声明书/u', $paragraphText) === 1) {
                $isAnnex = true;
            }
            $html .= book_contract_render_paragraph($child, $namespace, $images, $styleMap, $isAnnex);
        } elseif ($name === 'tbl') {
            $html .= book_contract_render_table($child, $namespace, $images, $styleMap, $isAnnex);
        }
    }
    $html .= '</div></div>';
    $html .= '<style>'
        . '.aw-contract-pages{display:flex;flex-direction:column;align-items:center;gap:18px;min-width:0}'
        . '.aw-contract-page{position:relative;box-sizing:border-box;flex:none;width:' . $pageWidth . 'mm;height:' . $pageHeight . 'mm;padding:' . $marginTop . 'mm ' . $marginRight . 'mm ' . $marginBottom . 'mm ' . $marginLeft . 'mm;background:#fff;color:#252525;box-shadow:0 4px 24px rgba(20,30,50,.12);font-family:"宋体","Songti SC",SimSun,serif;font-size:10.5pt;line-height:1.49}'
        . '.aw-contract-page__content{display:flow-root;box-sizing:border-box;position:static;width:100%;height:' . $contentHeight . 'mm;overflow:visible}'
        . '.aw-contract-page p{margin:0;text-align:justify;white-space:pre-wrap;overflow-wrap:anywhere}'
        . '.aw-contract-page .contract-party-primary{text-indent:10.5pt}'
        . '.aw-contract-page .contract-party-secondary{text-indent:10.5pt!important}'
        . '.aw-contract-page .contract-signature-labels{display:grid;grid-template-columns:85.53mm minmax(0,1fr);text-indent:0!important}'
        . '.aw-contract-page .contract-signature-labels span{display:block;white-space:nowrap}'
        . '.aw-contract-page .contract-author-signature{margin:2mm 0 0 2mm}'
        . '.aw-contract-page .contract-author-signature span{font-size:10.5pt!important}'
        . '.aw-contract-page .contract-final-signature,.aw-contract-page .contract-final-signature-date{text-align:right!important;line-height:1.35!important;color:#222}'
        . '.aw-contract-page .contract-final-signature__label,.aw-contract-page .contract-final-signature__name,.aw-contract-page .contract-final-signature__date{font-size:10.5pt!important;color:#222}'
        . '.aw-contract-page .contract-final-signature__name,.aw-contract-page .contract-final-signature__date{display:inline-block}'
        . '.aw-contract-page .contract-annex{line-height:1.4!important}'
        . '.aw-contract-page .contract-signature-date{text-indent:7mm}'
        . '.aw-contract-page .contract-signature-date .contract-image--anchor{transform:none}'
        . '.aw-contract-page .contract-table{width:100%;border-collapse:collapse}'
        . '.aw-contract-page .contract-table td{border:1px solid #d9dce3;padding:4pt;vertical-align:top}'
        . '.aw-contract-page .contract-image--anchor{pointer-events:none}'
        . '.aw-contract-flow{position:absolute!important;left:-100000px!important;top:0!important;visibility:hidden!important;pointer-events:none!important;box-sizing:border-box!important;width:' . $contentWidth . 'mm!important;font-family:"宋体","Songti SC",SimSun,serif!important;font-size:10.5pt!important;line-height:1.49!important}'
        . '.aw-contract-flow p{margin:0;text-align:justify;white-space:pre-wrap;overflow-wrap:anywhere}'
        . '@media(max-width:700px){.aw-contract-pages{align-items:stretch}.aw-contract-page{width:100%;height:auto;min-height:0;padding:24px 18px}.aw-contract-page__content{height:auto}.aw-contract-page .contract-signature-labels{grid-template-columns:minmax(0,1fr) auto;gap:12px}.aw-contract-page .contract-author-signature{margin:0}.aw-contract-page .contract-signature-date{text-indent:0}.aw-contract-page .contract-signature-date .contract-image--anchor{position:relative!important;left:auto!important;top:auto!important;transform:none;display:block;width:72px!important;height:72px!important;margin:8px auto}.aw-contract-pages--mobile .contract-image--anchor{position:relative!important;left:auto!important;top:auto!important;display:block;width:72px!important;height:72px!important;margin:8px auto}.aw-contract-flow{width:calc(100vw - 80px)!important}}'
        . '</style>' . book_contract_preview_pagination_script();
    return $html;
}

function book_contract_ensure_storage()
{
    $directory = ROOT_PATH . '/uploads/contracts';
    if (!is_dir($directory) && !@mkdir($directory, 0770, true) && !is_dir($directory)) {
        return false;
    }
    $denyFile = $directory . '/.htaccess';
    if (!is_file($denyFile)) {
        $denyRules = "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n"
            . "<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n";
        @file_put_contents($denyFile, $denyRules, LOCK_EX);
    }
    $indexFile = $directory . '/index.html';
    if (!is_file($indexFile)) {
        @file_put_contents($indexFile, '', LOCK_EX);
    }
    return is_writable($directory);
}

function book_contract_generate_docx($contractId, $bookId, $snapshot, &$fileName)
{
    $template = book_contract_template_path();
    if (!is_file($template) || !class_exists('ZipArchive') || !book_contract_ensure_storage()) {
        return false;
    }
    $date = preg_replace('/[^0-9]/', '', (string) ($snapshot['contract_date'] ?? ''));
    $fileName = 'book-contract-' . (int) $contractId . '-' . (int) $bookId . '-' . $date . '.docx';
    $directory = ROOT_PATH . '/uploads/contracts';
    $target = $directory . '/' . $fileName;
    $temporary = $target . '.tmp';
    if (!@copy($template, $temporary)) {
        return false;
    }
    $zip = new ZipArchive();
    if ($zip->open($temporary) !== true) {
        @unlink($temporary);
        return false;
    }
    $xmlText = $zip->getFromName('word/document.xml');
    if (!is_string($xmlText)) {
        $zip->close();
        @unlink($temporary);
        return false;
    }
    $xmlText = book_contract_replace_red_fields($xmlText, $snapshot);
    if (!is_string($xmlText) || !$zip->deleteName('word/document.xml') || !$zip->addFromString('word/document.xml', $xmlText)) {
        $zip->close();
        @unlink($temporary);
        return false;
    }
    if (!$zip->close() || !@rename($temporary, $target)) {
        @unlink($temporary);
        return false;
    }
    return true;
}

function book_contract_resolve_file($fileName)
{
    if (!is_string($fileName) || !preg_match('/^book-contract-[0-9]+-[0-9]+-[0-9]{8}\.docx$/', $fileName)) {
        return false;
    }
    $path = ROOT_PATH . '/uploads/contracts/' . $fileName;
    return is_file($path) ? $path : false;
}

function book_contract_stream_file($fileName)
{
    $path = book_contract_resolve_file($fileName);
    if (!$path) {
        http_response_code(404);
        exit('合同文件不存在');
    }
    header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
    header('Content-Disposition: attachment; filename="' . basename($fileName) . '"');
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: private, no-store, max-age=0');
    readfile($path);
    exit();
}

function book_contract_current_for_book($bookId)
{
    global $dsql;
    $bookId = (int) $bookId;
    if (!$bookId) {
        return array();
    }
    $row = $dsql->one("select * from ay_book_contract where book_id=$bookId order by id desc limit 1", 1);
    return is_array($row) ? $row : array();
}

function book_contract_decode_snapshot($encoded)
{
    $decoded = base64_decode((string) $encoded, true);
    if ($decoded === false) {
        return array();
    }
    $data = json_decode($decoded, true);
    return is_array($data) ? $data : array();
}

// 关键锁查询必须从 master 读取；区分查询异常（null）与无记录（空数组）。
function book_contract_master_row($sql)
{
    global $dsql;
    $result = $dsql->query($sql);
    if (is_object($result) && method_exists($result, 'fetch_assoc')) {
        $row = $result->fetch_assoc();
        if (method_exists($result, 'free')) {
            $result->free();
        }
        return is_array($row) ? $row : array();
    }
    return null;
}

// $fullEditor is supplied only by the authenticated old/V2 controller, never request data.
function book_contract_start($bookId, $actorType, $actorUid, bool $fullEditor = false)
{
    global $dsql;
    $bookId = (int) $bookId;
    $actorUid = (int) $actorUid;
    if (!$bookId || !$actorUid || !in_array($actorType, array('author', 'editor'), true)) {
        return array('ok' => false, 'message' => '签约信息不完整');
    }

    // 先定位作者；事务内按删除路径相同的顺序锁住会员行，再重新读取作品。
    $initialBook = $dsql->one("select uid from ay_content where id=$bookId limit 1", 1);
    $lockUid = (int) ($initialBook['uid'] ?? 0);
    if (!$lockUid) {
        return array('ok' => false, 'message' => '作品不存在或尚未通过审核');
    }
    $dsql->query('START TRANSACTION');
    $member = book_contract_master_row("select ucode from ay_member where ucode=$lockUid limit 1 for update");
    if (!$member) {
        $dsql->query('ROLLBACK');
        return array('ok' => false, 'message' => '作者账号不存在，无法发起签约');
    }
    $book = book_contract_master_row("select id,title,uid,ucode,status,gtype,subscode,ico,description from ay_content where id=$bookId limit 1 for update");
    if (!is_array($book) || (int) ($book['uid'] ?? 0) !== $lockUid) {
        $dsql->query('ROLLBACK');
        return array('ok' => false, 'message' => '作品不存在或作者已变更');
    }
    if (!is_array($book) || (int) $book['status'] !== 1) {
        $dsql->query('ROLLBACK');
        return array('ok' => false, 'message' => '作品不存在或尚未通过审核');
    }
    if ($actorType === 'author') {
        if ((int) $book['uid'] !== $actorUid) {
            $dsql->query('ROLLBACK');
            return array('ok' => false, 'message' => '只能为自己的作品申请签约');
        }
        $profile = book_contract_profile($actorUid);
        $missing = book_contract_profile_required_missing($profile);
        if ($missing) {
            $dsql->query('ROLLBACK');
            return array('ok' => false, 'message' => '请先到作者资料补全：' . implode('、', $missing));
        }
        $wordTotals = author_book_word_totals($actorUid);
        $words = (int) $book['gtype'] === 4 && isset($wordTotals[$bookId])
            ? (int) $wordTotals[$bookId]['words']
            : (int) $book['subscode'];
        if ($words < 10000 || trim(strip_tags((string) $book['ico'])) === '' || trim(strip_tags((string) $book['description'])) === '') {
            $dsql->query('ROLLBACK');
            return array('ok' => false, 'message' => '作品需达到一万字，并完善封面与简介后才可申请');
        }
    } elseif (!$fullEditor && (int) $book['ucode'] !== 0 && (int) $book['ucode'] !== $actorUid && $actorUid !== 10001) {
        $dsql->query('ROLLBACK');
        return array('ok' => false, 'message' => '只能为分配给自己的作品发起签约');
    }
    $current = book_contract_master_row("select id,status from ay_book_contract where book_id=$bookId order by id desc limit 1 for update");
    $currentStatus = (string) ($current['status'] ?? '');
    if ($current === null || in_array($currentStatus, array('pending_editor', 'pending_author', 'signed'), true)) {
        $dsql->query('ROLLBACK');
        return array('ok' => false, 'message' => '该作品已有签约申请或有效合同');
    }
    $authorUid = (int) $book['uid'];
    $editorUid = (int) $book['ucode'];
    $initiatorUid = $actorUid;
    if ($actorType === 'author') {
        $status = 'pending_editor';
        $authorAgreed = 'NOW()';
        $editorAgreed = 'NULL';
    } else {
        $status = 'pending_author';
        $authorAgreed = 'NULL';
        $editorAgreed = 'NOW()';
        if (!$editorUid) {
            $editorUid = $actorUid;
        }
    }
    $inserted = $dsql->amd("insert into ay_book_contract (book_id,author_uid,editor_ucode,initiator_type,initiator_uid,status,author_agreed_at,editor_agreed_at,source,created_at,updated_at) values ($bookId,$authorUid,$editorUid,'$actorType',$initiatorUid,'$status',$authorAgreed,$editorAgreed,'workflow',NOW(),NOW())");
    if (!$inserted) {
        $dsql->query('ROLLBACK');
        return array('ok' => false, 'message' => '签约申请保存失败，请稍后重试');
    }
    $newRecord = book_contract_master_row("select id from ay_book_contract where book_id=$bookId order by id desc limit 1");
    $newId = (int) ($newRecord['id'] ?? 0);
    if (!$newId) {
        $dsql->query('ROLLBACK');
        return array('ok' => false, 'message' => '签约申请保存失败，请稍后重试');
    }
    $dsql->query('COMMIT');
    return array('ok' => true, 'id' => $newId);
}

function book_contract_agree($contractId, $side, $actorUid, bool $fullEditor = false)
{
    global $dsql;
    $contractId = (int) $contractId;
    $actorUid = (int) $actorUid;
    if (!$contractId || !$actorUid || !in_array($side, array('author', 'editor'), true)) {
        return array('ok' => false, 'message' => '签约信息不完整');
    }
    $dsql->query('START TRANSACTION');
    // 与删除检查锁定的是同一合同行，避免在 slave 上读到已失效的待确认状态。
    $record = book_contract_master_row("select * from ay_book_contract where id=$contractId for update");
    if (!$record) {
        $dsql->query('ROLLBACK');
        return array('ok' => false, 'message' => '签约记录不存在');
    }
    if ($side === 'author') {
        if ((int) $record['author_uid'] !== $actorUid || (string) $record['status'] !== 'pending_author') {
            $dsql->query('ROLLBACK');
            return array('ok' => false, 'message' => '当前作品没有等待你的确认');
        }
        $dsql->amd("update ay_book_contract set author_agreed_at=NOW(),updated_at=NOW() where id=$contractId and status='pending_author'");
    } else {
        $book = book_contract_book((int) $record['book_id']);
        if (!$fullEditor && $actorUid !== 10001 && (int) $book['ucode'] !== 0 && (int) $book['ucode'] !== $actorUid) {
            $dsql->query('ROLLBACK');
            return array('ok' => false, 'message' => '无权处理其他责编负责的作品');
        }
        if ((string) $record['status'] !== 'pending_editor') {
            $dsql->query('ROLLBACK');
            return array('ok' => false, 'message' => '当前作品没有等待编辑确认');
        }
        $dsql->amd("update ay_book_contract set editor_ucode=IF(editor_ucode=0,$actorUid,editor_ucode),editor_agreed_at=NOW(),updated_at=NOW() where id=$contractId and status='pending_editor'");
    }
    $record = book_contract_master_row("select * from ay_book_contract where id=$contractId limit 1");
    if (!$record) {
        $dsql->query('ROLLBACK');
        return array('ok' => false, 'message' => '签约记录不存在');
    }
    if (empty($record['author_agreed_at']) || empty($record['editor_agreed_at'])) {
        $dsql->query('COMMIT');
        return array('ok' => true, 'signed' => false);
    }
    $book = book_contract_book((int) $record['book_id']);
    $profile = book_contract_profile((int) $record['author_uid']);
    $missing = book_contract_profile_required_missing($profile);
    if ($missing) {
        $dsql->query('ROLLBACK');
        return array('ok' => false, 'message' => '作者资料缺少：' . implode('、', $missing) . '，请补全后重新确认');
    }
    $date = date('Y-m-d');
    $contractNo = (int) $record['book_id'] . '-' . date('Ymd');
    $snapshot = book_contract_snapshot($book, $profile, $contractNo, $date, false);
    $fileName = '';
    if (!book_contract_generate_docx($contractId, (int) $record['book_id'], $snapshot, $fileName)) {
        $dsql->query('ROLLBACK');
        return array('ok' => false, 'message' => '合同生成失败，请检查模板文件与上传目录权限');
    }
    $encoded = base64_encode(json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $dsql->amd("update ay_book_contract set status='signed',signed_at=NOW(),contract_no='$contractNo',contract_file='$fileName',contract_data='$encoded',updated_at=NOW() where id=$contractId");
    $dsql->query('COMMIT');
    return array('ok' => true, 'signed' => true, 'file' => $fileName);
}

function book_contract_reject($contractId, $side, $actorUid, bool $fullEditor = false)
{
    global $dsql;
    $contractId = (int) $contractId;
    $actorUid = (int) $actorUid;
    if (!$contractId || !$actorUid || !in_array($side, array('author', 'editor'), true)) {
        return array('ok' => false, 'message' => '签约信息不完整');
    }
    $initial = book_contract_master_row("select id,book_id from ay_book_contract where id=$contractId");
    $bookId = (int) ($initial['book_id'] ?? 0);
    if (!$bookId) {
        return array('ok' => false, 'message' => '签约记录不存在');
    }
    $dsql->query('START TRANSACTION');
    // Match book_contract_start() lock order: book first, then contract. The
    // master row lock also prevents a stale replica from authorizing a former editor.
    $book = book_contract_master_row("select id,ucode from ay_content where id=$bookId for update");
    if (!is_array($book) || !$book) {
        $dsql->query('ROLLBACK');
        return array('ok' => false, 'message' => '签约记录不存在');
    }
    $record = book_contract_master_row("select * from ay_book_contract where id=$contractId for update");
    if (!is_array($record) || !$record || (int) ($record['book_id'] ?? 0) !== $bookId) {
        $dsql->query('ROLLBACK');
        return array('ok' => false, 'message' => '签约记录不存在');
    }
    $expectedStatus = $side === 'author' ? 'pending_author' : 'pending_editor';
    if ($side === 'author') {
        if ((int) $record['author_uid'] !== $actorUid || (string) $record['status'] !== $expectedStatus) {
            $dsql->query('ROLLBACK');
            return array('ok' => false, 'message' => '当前作品没有等待你的确认');
        }
    } else {
        if ((string) $record['status'] !== $expectedStatus
            || (!$fullEditor && $actorUid !== 10001 && (int) ($book['ucode'] ?? 0) !== 0 && (int) ($book['ucode'] ?? 0) !== $actorUid)) {
            $dsql->query('ROLLBACK');
            return array('ok' => false, 'message' => '无权处理这条签约申请');
        }
    }
    $updated = $dsql->amd("update ay_book_contract set status='rejected',updated_at=NOW() where id=$contractId and status='$expectedStatus'");
    if (!$updated) {
        $dsql->query('ROLLBACK');
        return array('ok' => false, 'message' => '签约状态已变化，请刷新后重试');
    }
    $dsql->query('COMMIT');
    return array('ok' => true, 'status' => 'rejected');
}

function book_contract_cancel($contractId, $actorUid, bool $fullEditor = false)
{
    global $dsql;
    $contractId = (int) $contractId;
    $actorUid = (int) $actorUid;
    if ((!$fullEditor && $actorUid !== 10001) || !$contractId || !$actorUid) {
        return array('ok' => false, 'message' => '只有总管理员可以取消签约状态');
    }
    $dsql->query('START TRANSACTION');
    $record = book_contract_master_row("select id,status from ay_book_contract where id=$contractId for update");
    if (!is_array($record) || !$record || (string) $record['status'] !== 'signed') {
        $dsql->query('ROLLBACK');
        return array('ok' => false, 'message' => '只有有效签约记录可以设置为已取消');
    }
    $updated = $dsql->amd("update ay_book_contract set status='cancelled',cancelled_at=NOW(),updated_at=NOW() where id=$contractId and status='signed'");
    if (!$updated) {
        $dsql->query('ROLLBACK');
        return array('ok' => false, 'message' => '签约状态已变化，请刷新后重试');
    }
    $dsql->query('COMMIT');
    return array('ok' => true, 'status' => 'cancelled');
}

function book_contract_update_legacy_fields($contractId, $fields)
{
    global $dsql;
    $contractId = (int) $contractId;
    $record = $contractId ? $dsql->one("select * from ay_book_contract where id=$contractId limit 1", 1) : array();
    if (!$record || (string) $record['source'] !== 'legacy' || !in_array((string) $record['status'], array('signed', 'cancelled'), true)) {
        return array('ok' => false, 'message' => '只有历史签约合同可以补充资料');
    }
    $limits = array(
        'author_name' => array('xingming', 255, '作者真实姓名'),
        'pen_name' => array('nickname', 100, '作者笔名'),
        'mobile' => array('usermobile', 20, '手机号'),
        'qq' => array('qq', 50, 'QQ号'),
        'username' => array('username', 100, '作者账号名')
    );
    $profile = book_contract_profile((int) $record['author_uid']);
    foreach ($limits as $field => $settings) {
        $value = trim(strip_tags((string) ($fields[$field] ?? '')));
        $cleaned = preg_replace('/[\x00-\x1F\x7F]/u', '', $value);
        $value = is_string($cleaned) ? $cleaned : '';
        if ($value === '') {
            return array('ok' => false, 'message' => '请填写' . $settings[2]);
        }
        if (mb_strlen($value, 'UTF-8') > $settings[1]) {
            return array('ok' => false, 'message' => $settings[2] . '长度超出限制');
        }
        $profile[$settings[0]] = $value;
    }
    $book = book_contract_book((int) $record['book_id']);
    $previous = book_contract_decode_snapshot($record['contract_data'] ?? '');
    $contractNo = (string) ($record['contract_no'] ?? '');
    if ($contractNo === '') {
        $contractNo = (int) $record['book_id'] . '-' . date('Ymd');
    }
    $contractDate = (string) ($previous['contract_date'] ?? '');
    if ($contractDate === '') {
        $datePart = substr($contractNo, strrpos($contractNo, '-') + 1);
        $dateObject = DateTime::createFromFormat('Ymd', $datePart);
        $contractDate = $dateObject ? $dateObject->format('Y-m-d') : date('Y-m-d');
    }
    $snapshot = book_contract_snapshot($book, $profile, $contractNo, $contractDate, true);
    $fileName = '';
    if (!book_contract_generate_docx($contractId, (int) $record['book_id'], $snapshot, $fileName)) {
        return array('ok' => false, 'message' => '合同重新生成失败，请检查模板和目录权限');
    }
    $encoded = base64_encode(json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $updated = $dsql->amd("update ay_book_contract set contract_no='$contractNo',contract_file='$fileName',contract_data='$encoded',updated_at=NOW() where id=$contractId and source='legacy'");
    if (!$updated) {
        // Mysqli::affected_rows is zero both for a failed condition and for an
        // identical same-second save; verify persisted values on the master.
        $stored = book_contract_master_row(
            "select contract_no,contract_file,contract_data from ay_book_contract where id=$contractId and source='legacy'"
        );
        if (!is_array($stored) || !$stored
            || (string) ($stored['contract_no'] ?? '') !== $contractNo
            || (string) ($stored['contract_file'] ?? '') !== $fileName
            || (string) ($stored['contract_data'] ?? '') !== $encoded) {
            return array('ok' => false, 'message' => '历史合同资料保存失败，请稍后重试');
        }
    }
    return array('ok' => true);
}

function book_contract_record_list($authorUid, $limit = 200)
{
    global $dsql;
    $authorUid = (int) $authorUid;
    $limit = max(1, min(500, (int) $limit));
    if (!$authorUid) {
        return array();
    }
    return (array) $dsql->all("select bc.*,c.title from ay_book_contract bc inner join ay_content c on c.id=bc.book_id where bc.author_uid=$authorUid order by bc.id desc limit $limit", 1);
}

function book_contract_author_books($authorUid)
{
    global $dsql;
    $authorUid = (int) $authorUid;
    if (!$authorUid) {
        return array();
    }
    $profile = book_contract_profile($authorUid);
    $missingProfile = book_contract_profile_required_missing($profile);
    $wordTotals = author_book_word_totals($authorUid);
    $books = (array) $dsql->all("select id,title,status,gtype,subscode,ico,description from ay_content where uid=$authorUid and status in(0,1,2) order by id desc", 1);
    foreach ($books as &$book) {
        $bookId = (int) $book['id'];
        $words = (int) $book['gtype'] === 4 && isset($wordTotals[$bookId])
            ? (int) $wordTotals[$bookId]['words']
            : (int) $book['subscode'];
        $current = book_contract_current_for_book($bookId);
        $book['words'] = $words;
        $book['contract'] = $current;
        $book['eligible'] = (int) $book['status'] === 1
            && $words >= 10000
            && trim(strip_tags((string) $book['ico'])) !== ''
            && trim(strip_tags((string) $book['description'])) !== ''
            && !$missingProfile
            && (!is_array($current) || !in_array((string) ($current['status'] ?? ''), array('pending_editor', 'pending_author', 'signed'), true));
        $book['missing_profile'] = $missingProfile;
    }
    unset($book);
    return $books;
}
