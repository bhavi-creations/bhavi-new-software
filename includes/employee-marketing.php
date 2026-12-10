<?php

/** Normalized marketing details for display/edit forms. */
function employee_marketing_extra_fields_for_form($input): array
{
    if (!is_array($input)) return [];
    $fields=[];
    foreach (array_slice($input, 0, 20, true) as $row) {
        if (!is_array($row)) continue;
        $label=$row['label']??'';
        $value=$row['value']??'';
        if (!is_scalar($label) || !is_scalar($value)) continue;
        $fields[]=['label'=>mb_substr(trim((string)$label),0,80),'value'=>mb_substr(trim((string)$value),0,150)];
    }
    return $fields;
}

function employee_marketing_extra_fields_from_json($json): array
{
    if (!is_string($json) || $json==='') return [];
    try { $decoded=json_decode($json,true,512,JSON_THROW_ON_ERROR); }
    catch (JsonException $e) { return []; }
    return employee_marketing_extra_fields_for_form($decoded);
}

/** Validate the repeatable custom marketing allowance/detail rows submitted by management. */
function employee_marketing_extra_fields_input($input): array
{
    if ($input===null || $input===[]) return [];
    if (!is_array($input) || count($input)>20) throw new InvalidArgumentException('Add no more than 20 extra marketing items.');
    $fields=[];
    foreach ($input as $row) {
        if (!is_array($row) || !is_string($row['label']??null) || !is_string($row['value']??null)) {
            throw new InvalidArgumentException('Enter a name and value for each extra marketing item.');
        }
        $label=trim($row['label']);
        $value=trim($row['value']);
        if ($label==='' && $value==='') continue;
        if ($label==='' || $value==='') throw new InvalidArgumentException('Complete both the name and value for each extra marketing item.');
        if (mb_strlen($label)>80 || mb_strlen($value)>150) throw new InvalidArgumentException('Extra marketing item names can be 80 characters and values 150 characters.');
        $fields[]=['label'=>$label,'value'=>$value];
    }
    return $fields;
}

function employee_marketing_extra_fields_summary($jsonOrFields): string
{
    $fields=is_array($jsonOrFields) ? employee_marketing_extra_fields_for_form($jsonOrFields) : employee_marketing_extra_fields_from_json($jsonOrFields);
    return implode(' · ',array_map(static fn(array $field): string=>$field['label'].': '.$field['value'],$fields));
}
