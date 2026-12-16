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

class Flash
{
    const TYPE_INFO = 'info';
    const TYPE_WARNING = 'warning';
    const TYPE_SUCCESS = 'success';
    const TYPE_ERROR = 'error';

    const TYPES = [self::TYPE_INFO, self::TYPE_WARNING, self::TYPE_SUCCESS, self::TYPE_ERROR];

    const CSS_CLASS_INFO = 'info';
    const CSS_CLASS_WARNING = 'warning';
    const CSS_CLASS_SUCCESS = 'success';
    const CSS_CLASS_ERROR = 'error';

    const SESSION_KEY = 'flash';
    const MESSAGE_KEY = 'message';
    const TYPE_KEY = 'type';

    protected static $instance = null;

    public $message;
    public $type;

    protected function __construct()
    {
        $this->message = $_SESSION[self::SESSION_KEY][self::MESSAGE_KEY];
        $this->type = $_SESSION[self::SESSION_KEY][self::TYPE_KEY];
    }

    public function get_css_class(array $base_class = ['flash', 'msg']): string
    {
        $cls = $base_class;
        switch ($this->type) {
            case self::TYPE_INFO:
                $cls[] = self::CSS_CLASS_INFO;
                break;
            case self::TYPE_WARNING:
                $cls[] = self::CSS_CLASS_WARNING;
                break;
            case self::TYPE_SUCCESS:
                $cls[] = self::CSS_CLASS_SUCCESS;
                break;
            case self::TYPE_ERROR:
                $cls[] = self::CSS_CLASS_ERROR;
                break;
        }
        return implode(' ', $cls);
    }

    public static function has(): bool
    {
        return isset($_SESSION[self::SESSION_KEY]);
    }

    public static function get(): ?self
    {
        if (isset($_SESSION[self::SESSION_KEY])) {
            if (!get_called_class()::$instance) {
                $classname = get_called_class();
                get_called_class()::$instance = new $classname();
            }
            return get_called_class()::$instance;
        }
        return null;
    }

    public static function destroy(): void
    {
        get_called_class()::$instance = null;
        unset($_SESSION[self::SESSION_KEY]);
    }
}
