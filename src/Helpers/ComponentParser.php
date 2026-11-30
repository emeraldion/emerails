<?php
/**
 *                                   _ __
 *   ___  ____ ___  ___  _________ _(_) /____
 *  / _ \/ __ `__ \/ _ \/ ___/ __ `/ / / ___/
 * /  __/ / / / / /  __/ /  / /_/ / / (__  )
 * \___/_/ /_/ /_/\___/_/   \__,_/_/_/____/
 *
 * (c) Claudio Procida 2008-2026
 *
 * @format
 */

namespace Emeraldion\EmeRails\Helpers;

use Emeraldion\EmeRails\Config;
use Emeraldion\EmeRails\Controllers\Controller;
use Emeraldion\EmeRails\Exceptions\ComponentParserException;

abstract class ComponentParser
{
    const COMPONENT_OPENING_TAG = '<x:';
    const COMPONENT_CLOSING_TAG_SIMPLE = '/>';
    const COMPONENT_CLOSING_TAG_CONTAINER = '</x:';

    const STATE_COMPONENT_NAME = 0;
    const STATE_ATTRIBUTE_LIST = 1;
    const STATE_ATTRIBUTE_NAME = 2;
    const STATE_ATTRIBUTE_NAME_EXPECTING_EQUAL = 3;
    const STATE_ATTRIBUTE_EQUAL = 4;
    const STATE_ATTRIBUTE_OPENING = 5;
    const STATE_ATTRIBUTE_VALUE = 6;
    const STATE_ATTRIBUTE_EXPRESSION = 7;
    const STATE_ATTRIBUTE_CLOSING_QUOTE = 8;
    const STATE_ATTRIBUTE_CLOSING_BRACE = 9;
    const STATE_CHILDREN = 10;
    const STATE_OPENING_TAG = 11;
    const STATE_CLOSING_TAG = 12;

    const ATTRIBUTE_NAME_CHILDREN = 'children';
    const ATTRIBUTE_TYPE_STRING = 'string';
    const ATTRIBUTE_TYPE_EXPRESSION = 'expression';

    const MAX_COMPONENTS = 128;
    const MAX_COMPONENT_LENGTH = 4096;

    const RESERVED_ATTRIBUTE_NAMES = ['action', 'name', 'type'];

    static $children_block_id = 0;

    public static function parse_contents(
        Controller $controller,
        string $contents,
        int $max_components = self::MAX_COMPONENTS,
        int $max_component_length = self::MAX_COMPONENT_LENGTH
    ): string {
        $ret = '';
        $component_code = '';

        if (strpos($contents, self::COMPONENT_OPENING_TAG) === false) {
            $ret = $contents;
        } else {
            $i = 0;
            while (($start_pos = strpos($contents, self::COMPONENT_OPENING_TAG)) !== false && $i < $max_components) {
                $ret .= substr($contents, 0, $start_pos);
                $contents = substr($contents, $start_pos + strlen(self::COMPONENT_OPENING_TAG));
                try {
                    $is_at_end = false;
                    $state = self::STATE_COMPONENT_NAME;
                    $has_parsed_children = false;
                    $component_name = '';
                    $component_code = self::COMPONENT_OPENING_TAG;
                    $attribute_name = '';
                    $attribute_type = null;
                    $attribute_quote = '';
                    $attribute_value = '';
                    $attributes = [];
                    $children = '';
                    $braces_count = 0;
                    $j = 0;
                    while (!$is_at_end && $j < $max_component_length) {
                        $c = getc($contents);
                        if (Config::get('RENDER_DEBUG')) {
                            $component_code .= $c;
                        }
                        // printf("Character: '%s'\n", $c);
                        switch ($state) {
                            case self::STATE_COMPONENT_NAME:
                                switch ($c) {
                                    case ' ':
                                    case "\t":
                                    case "\n":
                                        $state = self::STATE_ATTRIBUTE_LIST;
                                        break;
                                    case '>':
                                        $state = self::STATE_CHILDREN;
                                        break;
                                    case '/':
                                        $state = self::STATE_CLOSING_TAG;
                                        break;
                                    default:
                                        $component_name .= $c;
                                        // printf("Component name: '%s'\n", $component_name);
                                        break;
                                }
                                break;
                            case self::STATE_ATTRIBUTE_LIST:
                                switch ($c) {
                                    case '>':
                                        $state = self::STATE_CHILDREN;
                                        break;
                                    case '/':
                                        $state = self::STATE_CLOSING_TAG;
                                        break;
                                    case ' ':
                                    case "\t":
                                    case "\n":
                                        // Stay in STATE_ATTRIBUTE_LIST
                                        break;
                                    default:
                                        // if (is_alphanumeric($c)) {
                                        $state = self::STATE_ATTRIBUTE_NAME;
                                        $attribute_name = $c;
                                    // }
                                }
                                break;
                            case self::STATE_ATTRIBUTE_NAME:
                                switch ($c) {
                                    case ' ':
                                    case "\t":
                                    case "\n":
                                        $state = self::STATE_ATTRIBUTE_NAME_EXPECTING_EQUAL;
                                        break;
                                    case '=':
                                        $state = self::STATE_ATTRIBUTE_EQUAL;
                                        break;
                                    default:
                                        $attribute_name .= $c;
                                        break;
                                }
                                break;
                            case self::STATE_ATTRIBUTE_NAME_EXPECTING_EQUAL:
                                switch ($c) {
                                    case ' ':
                                    case "\t":
                                    case "\n":
                                        // Stay in STATE_ATTRIBUTE_NAME_EXPECTING_EQUAL
                                        break;
                                    case '=':
                                        $state = self::STATE_ATTRIBUTE_EQUAL;
                                        break;
                                    case '/':
                                        // Commit the previous attribute
                                        $attributes[$attribute_name] = [
                                            'value' => true,
                                            'type' => self::ATTRIBUTE_TYPE_EXPRESSION
                                        ];
                                        $state = self::STATE_CLOSING_TAG;
                                        break;
                                    default:
                                        // Commit the previous attribute
                                        $attributes[$attribute_name] = [
                                            'value' => true,
                                            'type' => self::ATTRIBUTE_TYPE_EXPRESSION
                                        ];
                                        // Start a new one
                                        $state = self::STATE_ATTRIBUTE_NAME;
                                        $attribute_name = $c;
                                        break;
                                }
                                break;
                            case self::STATE_ATTRIBUTE_EQUAL:
                                switch ($c) {
                                    case '"':
                                    case '\'':
                                        $state = self::STATE_ATTRIBUTE_VALUE;
                                        $attribute_quote = $c;
                                        break;
                                    case '{':
                                        $state = self::STATE_ATTRIBUTE_EXPRESSION;
                                        $braces_count += 1;
                                        break;
                                    case ' ':
                                    case "\t":
                                    case "\n":
                                        $state = self::STATE_ATTRIBUTE_OPENING;
                                        break;
                                    default:
                                        throw new ComponentParserException('Malformed attribute ' . $attribute_name);
                                }
                                break;
                            case self::STATE_ATTRIBUTE_OPENING: // Conflate with STATE_ATTRIBUTE_EQUAL ?
                                switch ($c) {
                                    case '"':
                                    case '\'':
                                        $state = self::STATE_ATTRIBUTE_VALUE;
                                        $attribute_quote = $c;
                                        break;
                                    case '{':
                                        $state = self::STATE_ATTRIBUTE_EXPRESSION;
                                        break;
                                    case ' ':
                                    case "\t":
                                    case "\n":
                                        // $state = self::STATE_ATTRIBUTE_OPENING;
                                        break;
                                    default:
                                        throw new ComponentParserException('Malformed attribute ' . $attribute_name);
                                }
                                break;
                            case self::STATE_ATTRIBUTE_VALUE:
                                switch ($c) {
                                    case $attribute_quote:
                                        // Commit the previous attribute
                                        $attributes[$attribute_name] = [
                                            'value' => $attribute_value,
                                            'type' => self::ATTRIBUTE_TYPE_STRING
                                        ];
                                        $state = self::STATE_ATTRIBUTE_LIST;
                                        // Reset attribute
                                        $attribute_name = '';
                                        $attribute_value = '';
                                        break;
                                    default:
                                        $attribute_value .= $c;
                                        break;
                                }
                                break;
                            case self::STATE_ATTRIBUTE_EXPRESSION:
                                switch ($c) {
                                    case '{':
                                        $braces_count += 1;
                                        $attribute_value .= $c;
                                        break;
                                    case '}':
                                        $braces_count -= 1;
                                        if ($braces_count === 0) {
                                            // Commit the previous attribute
                                            $attributes[$attribute_name] = [
                                                'value' => $attribute_value,
                                                'type' => self::ATTRIBUTE_TYPE_EXPRESSION
                                            ];
                                            $state = self::STATE_ATTRIBUTE_LIST;
                                            // Reset attribute
                                            $attribute_name = '';
                                            $attribute_value = '';
                                            break;
                                        }
                                        $attribute_value .= $c;
                                        break;
                                    default:
                                        $attribute_value .= $c;
                                        break;
                                }
                                break;
                            case self::STATE_CHILDREN:
                                if (!$has_parsed_children) {
                                    $contents = self::parse_contents(
                                        $controller,
                                        $contents,
                                        $max_components - 1,
                                        $max_component_length
                                    );
                                    $has_parsed_children = true;
                                }
                                $children .= $c;
                                if (strpos($contents, self::COMPONENT_CLOSING_TAG_CONTAINER) === 0) {
                                    if (
                                        strpos($contents, $component_name) ===
                                            strlen(self::COMPONENT_CLOSING_TAG_CONTAINER) &&
                                        strpos($contents, '>') ===
                                            strlen($component_name) + strlen(self::COMPONENT_CLOSING_TAG_CONTAINER)
                                    ) {
                                        $is_at_end = true;
                                        if (Config::get('RENDER_DEBUG')) {
                                            $ret .= h($component_code);
                                        }
                                        // Append children for evaluation
                                        [$children_var, $children_code] = self::render_children($children);
                                        $ret .= $children_code;
                                        $attributes[self::ATTRIBUTE_NAME_CHILDREN] = [
                                            'type' => self::ATTRIBUTE_TYPE_EXPRESSION,
                                            'value' => "\${$children_var}"
                                        ];
                                        // Append parsed component
                                        $ret .= self::render_component($component_name, $attributes);
                                        $contents = substr(
                                            $contents,
                                            strlen(self::COMPONENT_CLOSING_TAG_CONTAINER) + strlen($component_name) + 1 // '>'
                                        );
                                    } else {
                                        $bad_closing_tag = substr($contents, 0, strpos($contents, '>'));
                                        throw new ComponentParserException(
                                            'Unexpected closing tag: ' . $bad_closing_tag
                                        );
                                    }
                                }
                                break;
                            case self::STATE_OPENING_TAG:
                                // TODO: do we really need this?
                                break;
                            case self::STATE_CLOSING_TAG:
                                switch ($c) {
                                    case '>':
                                        $is_at_end = true;
                                        if (Config::get('RENDER_DEBUG')) {
                                            $ret .= h($component_code);
                                        }
                                        // Append parsed component
                                        $ret .= self::render_component($component_name, $attributes);
                                        // TODO: and pop the stack
                                        break;
                                    case ' ':
                                    case "\t":
                                    case "\n":
                                        // Stay in STATE_CLOSING_TAG
                                        break;
                                    default:
                                        throw new ComponentParserException('Unexpected character after \'/\': ', $c);
                                }
                                break;
                        }
                        $j += 1;
                        // printf("State: %d\n", $state);
                    }
                    if ($j >= $max_component_length) {
                        throw new ComponentParserException(
                            sprintf(
                                'Component <strong>%s</strong> exceeds the maximum allowed size of %s characters. Consider increasing the value of the MAX_COMPONENT_LENGTH config setting.',
                                $component_name,
                                self::MAX_COMPONENT_LENGTH
                            )
                        );
                    }
                } catch (ComponentParserException $e) {
                    $ret .= block_tag(
                        'div',
                        implode("\n", [
                            h3(l('component-parser-error-heading'), null),
                            block_tag('p', $e->getMessage(), null)
                        ]),
                        ['class' => 'msg error']
                    );
                } catch (\Throwable $t) {
                    throw $t;
                }

                // self::print_component($component_name, $attributes);

                $i += 1;
            }
            $ret .= $contents;
        }

        return $ret;
    }

    protected static function normalize_component_name(string $component_name): string
    {
        return str_replace('-', '_', strtolower($component_name));
    }

    protected static function normalize_attribute_name(string $attribute_name): string
    {
        return str_replace('-', '_', strtolower($attribute_name));
    }

    public static function print_component(string $component_name, array $attributes, $children = []): void
    {
        $attributes_string = "{\n";
        foreach ($attributes as $name => $attr) {
            ['value' => $value, 'type' => $type] = $attr;
            switch ($type) {
                case self::ATTRIBUTE_TYPE_STRING:
                    $ret .= "\t'$name' => '$value',\n";
                    break;
                case self::ATTRIBUTE_TYPE_EXPRESSION:
                    $ret .= "\t'$name' => $value,\n";
                    break;
            }
        }
        $attributes_string .= '    }';
        printf(
            <<<EOT
            {
                component: %s
                attributes: %s
            }
            EOT
            ,
            $component_name,
            $attributes_string
        );
    }

    protected static function print_attributes(array $attributes): string
    {
        $ret = "[\n";
        foreach ($attributes as $name => $attr) {
            // var_dump($attr);
            $name = self::normalize_attribute_name($name);
            if (in_array($name, self::RESERVED_ATTRIBUTE_NAMES)) {
                $name = '_' . $name;
            }
            ['value' => $value, 'type' => $type] = $attr;
            switch ($type) {
                case self::ATTRIBUTE_TYPE_STRING:
                    $multiline = $value && strpos($value, "\n") !== false;
                    $has_single_quotes = $value && strpos($value, "'") !== false;
                    if ($multiline || $has_single_quotes) {
                        $ret .= "\t'$name' => <<" . "<'EOA'\n$value\nEOA\n,";
                    } else {
                        $ret .= "\t'$name' => '$value',\n";
                    }
                    break;
                case self::ATTRIBUTE_TYPE_EXPRESSION:
                    if ($value === true) {
                        $ret .= "\t'$name' => true,\n";
                    } elseif ($value === false) {
                        $ret .= "\t'$name' => false,\n";
                    } else {
                        $ret .= "\t'$name' => $value,\n";
                    }
                    break;
            }
        }
        $ret .= "]\n";

        return $ret;
    }

    public static function render_component(string $component_name, array $attributes): string
    {
        $component_name_parts = explode(':', self::normalize_component_name($component_name));
        if (count($component_name_parts) == 1) {
            $controller = 'common';
            [$action] = $component_name_parts;
        } else {
            [$controller, $action] = $component_name_parts;
        }
        return sprintf(
            <<<EOT
            <?php
            \$this->render_component([
                'controller' => '%s',
                'action' => '%s',
                'props' => %s
            ]);
            ?>
            EOT
            ,
            $controller,
            $action,
            self::print_attributes($attributes)
        );
    }

    public static function render_children(string $children): array
    {
        $var_name = '__children__' . self::$children_block_id;

        $ret = [
            $var_name,
            sprintf(
                <<<EOT
                <?php
                ob_start();
                ?>
                {$children}
                <?php
                \${$var_name} = ob_get_clean();
                ?>
                EOT
            )
        ];

        self::$children_block_id += 1;

        return $ret;
    }

    public static function _reset_children_counter(): void
    {
        self::$children_block_id = 0;
    }
}
