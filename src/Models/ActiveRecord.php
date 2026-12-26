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

namespace Emeraldion\EmeRails\Models;

use Emeraldion\EmeRails\Config;
use Emeraldion\EmeRails\Db;
use Emeraldion\EmeRails\Exceptions\BadCastException;
use Emeraldion\EmeRails\Exceptions\FieldValidationException;
use Emeraldion\EmeRails\Exceptions\MissingForeignKeyException;
use Emeraldion\EmeRails\Exceptions\ParameterException;
use Emeraldion\EmeRails\Exceptions\RelationshipCardinalityException;
use Emeraldion\EmeRails\Exceptions\UnfulfilledJoinException;
use Emeraldion\EmeRails\Models\Relationship;

/**
 *  @class ActiveRecord
 *  @short The abstract base class for DB-backed model objects.
 *  @details Every object of a subclass of ActiveRecord are mapped 1:1 to records of a table in
 *  a relational Database. Naming conventions assume that if the ActiveRecord subclass is called
 *  <tt>MyProduct</tt>, database records are stored in a table called <tt>my_products</tt>.
 *  Conversely, if an object of another class is in a relation with your object, it is assumed that a
 *  foreign key called <tt>my_product_id</tt> exists in the other table. Of course this is overridable
 *  by setting explicitly <tt>$table_name</tt> and <tt>$foreign_key</tt> to a value of your choice.
 */
#[\AllowDynamicProperties]
abstract class ActiveRecord
{
    const DEFAULT_PK_COLUMN_NAME = 'id';
    const PARAM_AS = 'as';
    const PARAM_JOIN = 'join';
    const PARAM_MAYBE_JOIN = 'join?';
    const PARAM_KEY = 'key';
    const PARAM_ORDER_BY = 'order_by';
    const PARAM_START = 'start';
    const PARAM_STRICT = 'strict';
    const PARAM_LIMIT = 'limit';
    const PARAM_WHERE_CLAUSE = 'where_clause';
    // key function used to index relationship pairs
    const PARAM_KEY_FN = 'key_fn';

    const SQL_COMMAND_INSERT = 'INSERT';
    const SQL_COMMAND_INSERT_IGNORE = 'INSERT IGNORE';
    const SQL_COMMAND_UPDATE = 'UPDATE';
    const SQL_COMMAND_UPDATE_IGNORE = 'UPDATE IGNORE';

    const DEMUX_SEPARATOR = ':';

    /**
     *  @const READONLY_COLUMNS
     *  @short Array of read-only columns that must not be written by us.
     *  @details This is a list of columns that must not be written by models, cause
     *  they're typically set or updated by DB triggers.
     */
    const READONLY_COLUMNS = ['created_at', 'updated_at'];

    /**
     *  @const WRITEONLY_COLUMNS
     *  @short Array of write-only columns that must not be printed.
     *  @details This is a list of columns representing potentially sensitive data,
     *  e.g. password hashes, that must never be printed.
     */
    const WRITEONLY_COLUMNS = ['password'];

    /**
     *  @attr columns
     *  @short Array of columns for the model object.
     */
    static $columns = [];

    /**
     *  @attr column_info
     *  @short Array of column info for the model object.
     */
    static $column_info = [];

    /**
     *  @attr class_initialized
     *  @short Array containing initialization information for subclasses.
     */
    static $class_initialized = [];

    /**
     *  @attr belongs_to_classes
     *  @short Array containing information on parent tables for subclasses.
     */
    static $belongs_to_classes = [];

    /**
     *  @attr has_many_classes
     *  @short Array containing information on child tables for subclasses.
     */
    static $has_many_classes = [];

    /**
     *  @attr object_pool
     *  @short Pool of objects already fetched from database.
     */
    static $object_pool = [];

    /**
     *  @attr table_name
     *  @short Name of the table bound to this model class.
     */
    protected $table_name;

    /**
     *  @attr primary_key
     *  @short Name of the primary key column for the bound table.
     *  @details Set this attribute only when the primary key of the bound table is not the canonical <tt>id</tt>.
     */
    protected $primary_key = self::DEFAULT_PK_COLUMN_NAME;

    /**
     *  @attr primary_key_name
     *  @short Name of the primary key column for the bound table.
     *  @details Set this attribute only when the primary key of the bound table is not the canonical <tt>id</tt>.
     */
    protected static $primary_key_name = null;

    /**
     *  @attr actual_primary_key_names
     *  @short Name of the actual primary key column for the bound table.
     *  @details This is a dictionary of class name to actual primary key column name.
     *  The class property is read-only and it is set to the actual primary key of the
     *  ActiveRecord subclass when introspecting columns of the bound table.
     */
    protected static $actual_primary_key_names = [];

    /**
     *  @attr foreign_key_name
     *  @short Used to create the name of foreign key column in tables that are in a relationship with the bound table.
     *  @details Set this attribute only when the foreign key that references objects of this class
     *  is not the canonical name (e.g. 'product' for class Product).
     */
    protected $foreign_key_name;

    /**
     *  @attr values
     *  @short Array of values for the columns of model object.
     */
    private $values;

    /**
     *  @attr volatile
     *  @short Marks the object as a volatile model
     *  @details Volatile model objects cannot be persisted, i.e. saving and deleting won't
     *  work, and will trigger an <tt>E_USER_NOTICE</tt> error.
     */
    public $volatile = false;

    /**
     *  @fn __construct($_values)
     *  @short Constructs and initializes an ActiveRecord object.
     *  @details Due to the lack of a static class initialization method,
     *  the default constructor is in charge of gathering information about
     *  the bound table columns the first time an object is created. Subsequent
     *  creations will use the values stored in static class variables.
     *  Subclassers don't need to override the constructor. They can in turn
     *  override the <tt>init</tt> method in order to perform custom initialization.
     *  @param values Column values to initialize the object.
     */
    function __construct($_values = null)
    {
        $conn = Db::get_connection();

        $classname = get_class($this);
        $initialized = self::_is_initialized($classname);
        if (!$initialized) {
            $conn->prepare('DESCRIBE `{1}`', $this->get_table_name());
            $conn->exec();
            $columns = [];
            $column_info = [];
            while ($row = $conn->fetch_assoc()) {
                $columns[] = $row['Field'];
                $column_info[] = $row;
                if ($row['Key'] == 'PRI') {
                    self::$actual_primary_key_names[get_called_class()] = $row['Field'];
                }
            }
            self::_set_columns($classname, $columns);
            self::_set_column_info($classname, $column_info);
            self::_set_initialized($classname, true);
        }
        $columns = self::_get_columns($classname);
        if (!empty($_values)) {
            $this->values = [];
            foreach ($_values as $key => $val) {
                if (in_array($key, $columns)) {
                    // We can't be strict here as the data read from DB is untyped :(
                    $this->values[$key] = $this->validate_field($key, $val);
                }
            }
        }
        $this->init($_values);

        Db::close_connection($conn);
    }

    /**
     * @fn update_with($values)
     * @short Updates the fields of the ActiveRecord object
     * @details The method updates the fields of the receiver with the values from the argument under the keys
     * corresponding to the names of the respective columns
     * @param values Values to update the object.
     * @param strict Set to true to validate the fields.
     */
    function update_with(array $values, bool $strict = false): self
    {
        $columns = $this->get_column_names();
        foreach ($values as $key => $val) {
            if (in_array($key, $columns)) {
                $this->values[$key] = $this->validate_field($key, $val, $strict);
            }
        }
        return $this;
    }

    /**
     *  @fn init($values)
     *  @short Performs specialized initialization tasks.
     *  @details Subclassers will use this method to perform custom initialization.
     *  @note The default implementation sets the primary key name.
     *  @param values An array of column-value pairs to initialize the receiver.
     */
    protected function init($values)
    {
        $this->primary_key = $this::$primary_key_name ?? $this->primary_key;
    }

    /**
     *  @fn get_table_name
     *  @short Returns the name of the table bound to this class.
     *  @details This method returns the name of the table which contains
     *  data for objects of this class. If the ActiveRecord subclass is called <tt>MyRecord</tt>,
     *  the table name will be <tt>my_records</tt>. Of course you can override this behavior by
     *  setting explicitly the value of <tt>$table_name</tt> in the declaration of your class.
     */
    public function get_table_name()
    {
        if (!$this->table_name) {
            $classname = get_class($this);
            $parts = explode('\\', $classname);
            $classname = $parts[count($parts) - 1];
            $this->table_name = class_name_to_table_name($classname);
        }
        return $this->table_name;
    }

    /**
     *  @fn get_relationship_table_half_name
     *  @short Returns the half name of the relationship table for this class.
     *  @details This method returns the half name of the table which represents
     *  relationship data for objects of this class when in a many to many relationship with another
     *  class. If the ActiveRecord subclass is called <tt>Dog</tt>, the table half name will be <tt>dogs</tt>.
     *
     *  When in a relationship with another class, e.g. <tt>Owner</tt>, the resulting relationship table will be obtained
     *  by joining the two halves, sorted alphabetically, i.e. <tt>dogs_owners</tt>.
     *
     *  Subclassers can set a custom half name by setting explicitly the value of <tt>$relationship_table_half_name</tt>
     *  in the declaration of the class. If not overridden, this defaults to the return value of <tt>get_table_name()</tt>
     */
    public function get_relationship_table_half_name()
    {
        if (isset($this->relationship_table_half_name)) {
            return $this->relationship_table_half_name;
        }
        return $this->get_table_name();
    }

    /**
     *  @fn get_foreign_key_name
     *  @short Returns the name of the foreign key for this class.
     *  @details This method returns the name of the column to lookup when considering relations
     *  with objects of this class. If the ActiveRecord subclass is called <tt>MyRecord</tt>,
     *  the foreign key name will be <tt>my_record_id</tt>. Of course you can override this behavior by
     *  setting explicitly the value of <tt>$foreign_key_name</tt> in the declaration of your class.
     */
    public function get_foreign_key_name()
    {
        if (empty($this->foreign_key_name)) {
            $classname = strip_namespace(get_class($this));
            $this->foreign_key_name = class_name_to_foreign_key($classname);
        }
        return $this->foreign_key_name;
    }

    /**
     *  @fn get_primary_key
     *  @short Returns the name of the primary key for this class.
     *  @details This method returns the name of the primary key in the table bound to this class.
     *  By default, ActiveRecord considers as primary key a column named <tt>id</tt>. Of course you can override
     *  this behavior by setting explicitly the value of <tt>$primary_key</tt> in the declaration of your class.
     */
    public function get_primary_key()
    {
        return $this->get_primary_key_name();
    }

    /**
     *  @fn get_primary_key_name
     *  @short Returns the name of the primary key for this class.
     *  @details This method returns the name of the primary key in the table bound to this class.
     *  By default, ActiveRecord considers as primary key a column named <tt>id</tt>. Of course you can override
     *  this behavior by setting explicitly the value of <tt>$primary_key</tt> in the declaration of your class.
     */
    public function get_primary_key_name()
    {
        // Set to primary_key member for backwards compatibility
        $ret = $this->primary_key;
        // Set to static primary_key_name member (new way)
        if ($this::$primary_key_name) {
            $ret = $this::$primary_key_name;
        }
        return $ret;
    }

    /**
     *  @fn has_column($key)
     *  @short Verifies the existence of a column named <tt>key</tt> in the bound table.
     *  @param key The name of the column to check.
     */
    public function has_column($key)
    {
        $classname = get_class($this);
        $columns = self::_get_columns($classname);
        return in_array($key, $columns);
    }

    /**
     *  @fn get_column_names()
     *  @short Returns a list of column names in the bound table, equivalent to the object's fields
     */
    public function get_column_names()
    {
        $classname = get_class($this);
        $columns = self::_get_columns($classname);
        return $columns;
    }

    /**
     *  @fn get_column_names_for_query($with_prefix = false)
     *  @short Returns the list of column names for a SELECT query
     *  @details This method can be used to return a list of columns for a query. Additionally, the caller
     *  can request the column names to be aliased for multiplexing in a multi-table query, e.g. a JOIN.
     *  @param with_prefix Set to true to create aliases with the table name as a prefix
     */
    public function get_column_names_for_query($with_prefix = false)
    {
        $columns = array_map(function ($c) use ($with_prefix) {
            return $with_prefix
                ? sprintf(
                    '`%s`.`%s` AS `%s%s%s`',
                    $this->get_table_name(),
                    $c,
                    $this->get_table_name(),
                    get_called_class()::DEMUX_SEPARATOR,
                    $c
                )
                : sprintf('`%s`.`%s`', $this->get_table_name(), $c);
        }, $this->get_column_names());
        return $columns;
    }

    /**
     *  @fn demux_column_names($columns)
     *  @short Demuxes a list of prefixed columns to intercept values of interest
     *  @details This method can be used to filter a list of columns returned by a multi-table query, capturing
     *  only those of interest to the receiving object.
     *  @param columns The list of columns to filter
     *  @param validate Validates the values of the columns
     */
    public function demux_column_names($columns, $validate = false)
    {
        $ret = [];
        foreach ($columns as $muxed_key => $val) {
            if (strpos($muxed_key, $this->get_table_name()) === 0) {
                $key = last(explode(get_called_class()::DEMUX_SEPARATOR, $muxed_key));
                $ret[$key] = $validate ? $this->validate_field($key, $val) : $val;
            }
        }
        return $ret;
    }

    /**
     *  @fn belongs_to($class_or_table_name)
     *  @short Loads the parent of the receiver in a one-to-many relationship.
     *  @details This method tries to find the owner of the current object via its foreign key. The method
     *  returns early if the fk column is null.
     *  @param class_or_table_name The name of the parent class or table.
     *  @param params An array of conditions. For the semantics, see find_all
     *  @return ret Handle to the relationship between the receiver class and the parent class
     */
    public function belongs_to($class_or_table_name, $params = [])
    {
        $columns = $this->get_column_names();
        try {
            // Assume class name and obtain table name
            $ownerclass = $class_or_table_name;
            $owner = new $ownerclass();
            $unqualified_ownerclass = get_unqualified_class($owner);
            $table_name = $owner->get_table_name();
        } catch (\Throwable $t) {
            // Assume table name and infer class name
            $table_name = $class_or_table_name;
            $ownerclass = $unqualified_ownerclass = table_name_to_class_name($table_name);
            $owner = new $ownerclass();
            trigger_error(
                sprintf(
                    '%s::%s was invoked with a table name instead of a class name. This behavior is deprecated and will be removed in a future milestone. Please refactor your code to use class names.',
                    get_class($this),
                    __FUNCTION__
                ),
                E_USER_DEPRECATED
            );
        }
        $fk = null;
        $fk_column = false;
        if (isset($params[self::PARAM_KEY]) && in_array($params[self::PARAM_KEY], $columns)) {
            $fk_column = $params[self::PARAM_KEY];
        } elseif (in_array($owner->get_foreign_key_name(), $columns)) {
            $fk_column = $owner->get_foreign_key_name();
        } elseif (in_array(table_name_to_foreign_key($table_name), $columns)) {
            $fk_column = table_name_to_foreign_key($table_name);
        }
        if ($fk_column && array_key_exists($fk_column, $this->values)) {
            $fk = $this->values[$fk_column];
        }
        $ret = false;
        if ($fk) {
            $ret = $owner->find_by_id($fk);
        }
        $owner_member_name = isset($params[self::PARAM_AS])
            ? $params[self::PARAM_AS]
            : camel_case_to_joined_lower($unqualified_ownerclass);
        if ($ret) {
            $this->values[$owner_member_name] = $owner;
            $owner->values[camel_case_to_joined_lower(get_unqualified_class($this))] = $this;

            return Relationship::one_to_one(get_called_class(), $ownerclass)->between($this, $owner);
        }
        // Unset previously set value
        unset($this->values[$owner_member_name]);

        return $ret;
    }

    /**
     *  @fn has_many($class_or_table_name, $params)
     *  @short Loads the children of the receiver in a one-to-many relationship.
     *  @param class_or_table_name The name of the child class or table.
     *  @param params An array of conditions. For the semantics, see find_all
     *  @return ret Handle to the relationship between the receiver class and the child class
     *  @see find_all
     */
    public function has_many($class_or_table_name, $params = [])
    {
        try {
            // Assume class name and obtain table name
            $childclass = $class_or_table_name;
            $child = new $childclass();
            $unqualified_childclass = get_unqualified_class($child);
            $table_name = $child->get_table_name();
        } catch (\Throwable $t) {
            // Assume table name and infer class name
            $table_name = $class_or_table_name;
            $childclass = $unqualified_childclass = table_name_to_class_name($table_name);
            $child = new $childclass();
            trigger_error(
                sprintf(
                    '%s::%s was invoked with a table name instead of a class name. This behavior is deprecated and will be removed in a future milestone. Please refactor your code to use class names.',
                    get_class($this),
                    __FUNCTION__
                ),
                E_USER_DEPRECATED
            );
        }
        $fkey = $this->get_foreign_key_name();
        if (isset($params[self::PARAM_WHERE_CLAUSE])) {
            $params[
                self::PARAM_WHERE_CLAUSE
            ] = "({$params[self::PARAM_WHERE_CLAUSE]}) AND `{$fkey}` = '{$this->values[$this->get_primary_key_name()]}' ";
        } else {
            $params[self::PARAM_WHERE_CLAUSE] = "`{$fkey}` = '{$this->values[$this->get_primary_key_name()]}' ";
        }
        $children = $child->find_all($params);
        $child_pk = $child->get_primary_key_name();
        $child_member_name = isset($params[self::PARAM_AS])
            ? $params[self::PARAM_AS]
            : pluralize(camel_case_to_joined_lower($unqualified_childclass));
        if (is_array($children) && count($children) > 0) {
            $dict = [];
            foreach ($children as $child) {
                $child_key =
                    isset($params[self::PARAM_KEY_FN]) && is_callable($params[self::PARAM_KEY_FN])
                        ? $params[self::PARAM_KEY_FN]($child)
                        : $child->$child_pk;
                $child->values[camel_case_to_joined_lower(get_unqualified_class($this))] = $this;
                $dict[$child_key] = $child;
            }
            $this->values[$child_member_name] = $dict;

            return Relationship::one_to_many(get_called_class(), $childclass)->among([$this], array_values($dict));
        } else {
            // Unset previously set value
            unset($this->values[$child_member_name]);
        }
        return false;
    }

    /**
     *  @fn count_has_many($class_or_table_name, $params)
     *  @short Counts the children of the receiver in a one-to-many relationship.
     *  @param class_or_table_name The name of the child class or table.
     *  @param params An array of conditions. For the semantics, see find_all
     *  @return ret The number of children
     *  @see find_all
     */
    public function count_has_many($class_or_table_name, $params = [])
    {
        try {
            // Assume class name and obtain table name
            $childclass = $class_or_table_name;
            $child = new $childclass();
            $table_name = $child->get_table_name();
        } catch (\Throwable $t) {
            // Assume table name and infer class name
            $table_name = $class_or_table_name;
            $childclass = table_name_to_class_name($table_name);
            $child = new $childclass();
            trigger_error(
                sprintf(
                    '%s::%s was invoked with a table name instead of a class name. This behavior is deprecated and will be removed in a future milestone. Please refactor your code to use class names.',
                    get_class($this),
                    __FUNCTION__
                ),
                E_USER_DEPRECATED
            );
        }
        $fkey = $this->get_foreign_key_name();
        if (isset($params[self::PARAM_WHERE_CLAUSE])) {
            $params[
                self::PARAM_WHERE_CLAUSE
            ] = "({$params[self::PARAM_WHERE_CLAUSE]}) AND `{$fkey}` = '{$this->values[$this->get_primary_key_name()]}' ";
        } else {
            $params[self::PARAM_WHERE_CLAUSE] = "`{$fkey}` = '{$this->values[$this->get_primary_key_name()]}' ";
        }
        return $child->count_all($params);
    }

    /**
     *  @fn has_and_belongs_to_many($class_or_table_name, $params)
     *  @short Loads the object network the receiver belongs to in a many-to-many relationship.
     *  @param class_or_table_name The name of the peer class or table.
     *  @param params An array of conditions. For the semantics, see find_all
     *  @return ret Handle to the relationship between the receiver class and the peer class
     *  @see find_all
     */
    public function has_and_belongs_to_many($class_or_table_name, $params = [])
    {
        $conn = Db::get_connection();

        try {
            // Assume class name and obtain table name
            $peerclass = $class_or_table_name;
            $peer = new $peerclass();
            $unqualified_peerclass = get_unqualified_class($peer);
            $table_name = $peer->get_table_name();
        } catch (\Throwable $t) {
            // Assume table name and infer class name
            $table_name = $class_or_table_name;
            $peerclass = $unqualified_peerclass = table_name_to_class_name($table_name);
            $peer = new $peerclass();
            trigger_error(
                sprintf(
                    '%s::%s was invoked with a table name instead of a class name. This behavior is deprecated and will be removed in a future milestone. Please refactor your code to use class names.',
                    get_class($this),
                    __FUNCTION__
                ),
                E_USER_DEPRECATED
            );
        }

        $pkey = $this->get_primary_key_name();
        $fkey = $this->get_foreign_key_name();
        $peer_pk = $peer->get_primary_key_name();
        $peer_fkey = $peer->get_foreign_key_name();

        $r = Relationship::many_to_many(get_called_class(), $peerclass);
        $relation_table = $r->get_table_name();

        $query = 'SELECT `{2}`.*, {9} FROM `{1}` JOIN `{2}` ON `{1}`.`{3}` = `{2}`.`{4}`';
        $is_join = !empty($params[self::PARAM_JOIN]);
        $is_maybe_join = !empty($params[self::PARAM_MAYBE_JOIN]);
        if ($is_join && $is_maybe_join) {
            throw new ParameterException(
                sprintf('[%s::%s] Only one of `join` and `join?` params is allowed.', get_class($this), __FUNCTION__)
            );
        }
        $has_join = $is_join || $is_maybe_join;
        $prepare_join_args = [];
        $prepare_join_columns = $peer->get_column_names_for_query(true);
        if ($has_join) {
            $joined_param = $is_maybe_join ? $params[self::PARAM_MAYBE_JOIN] : $params[self::PARAM_JOIN];
            if (!is_array($joined_param)) {
                $joined_param = [$joined_param];
            }
            $i = 0;
            foreach ($joined_param as $joined_classname) {
                $joined_obj = new $joined_classname();
                $unqualified_joined_classname = \get_unqualified_class($joined_obj);
                $query .= $is_maybe_join ? ' LEFT OUTER JOIN ' : ' JOIN ';
                $prepare_join_args = array_merge($prepare_join_args, [
                    $joined_obj->get_table_name(), // 5
                    $joined_obj->get_primary_key_name(), // 6
                    $joined_obj->get_foreign_key_name() // 7
                ]);
                $prepare_join_columns = array_merge(
                    $prepare_join_columns,
                    $joined_obj->get_column_names_for_query(true)
                );
                if ($joined_obj->has_column($peer_fkey)) {
                    $query .= sprintf('`{%d}` ON `{2}`.`{4}` = `{%d}`.`{3}`', 10 + $i, 10 + $i);
                } elseif ($peer->has_column($joined_obj->get_foreign_key_name())) {
                    $query .= sprintf('`{%d}` ON `{2}`.`{%d}` = `{%d}`.`{%d}`', 10 + $i, 12 + $i, 10 + $i, 11 + $i);
                } elseif ($r->has_column($joined_obj->get_foreign_key_name())) {
                    $query .= sprintf('`{%d}` ON `{1}`.`{%d}` = `{%d}`.`{%d}`', 10 + $i, 12 + $i, 10 + $i, 11 + $i);
                }
            }
        }
        // These must be at the end of the list
        $prepare_join_columns = array_merge($prepare_join_columns, $r->get_column_names_for_query(true));

        $query .=
            " WHERE (`{1}`.`{5}` = '{6}'" .
            (array_key_exists(self::PARAM_WHERE_CLAUSE, $params) ? ' AND ' . $params[self::PARAM_WHERE_CLAUSE] : '') .
            ') ' .
            'ORDER BY ' .
            ($params[self::PARAM_ORDER_BY] ?? '`{1}`.`{5}` ASC') .
            ' LIMIT {7}, {8}';

        $conn->prepare(
            $query,
            $relation_table, // 1
            $table_name, // 2
            $peer_fkey, // 3
            $peer_pk, // 4
            $fkey, // 5
            $this->values[$pkey], // 6
            $params[self::PARAM_START] ?? 0, // 7
            $params[self::PARAM_LIMIT] ?? 9999, // 8
            implode(', ', $prepare_join_columns), // 9
            ...$prepare_join_args
        );
        $conn->exec();

        $ret = false;
        $peer_member_name = isset($params[self::PARAM_AS])
            ? $params[self::PARAM_AS]
            : pluralize(camel_case_to_joined_lower($unqualified_peerclass));
        if ($conn->num_rows() > 0) {
            $this->values[$peer_member_name] = [];
            $dict = [];
            while ($row = $conn->fetch_assoc()) {
                // Fetch peer fields
                $peer_row = $peer->demux_column_names($row);
                // Fetch relationship fields with validation
                $r_row = $r->demux_column_names($row, true);
                // Fixup pkey from fkey
                $peer_row[$peer_pk] = $r_row[$peer_fkey];
                // Instantiate the peer
                $peer = new $peerclass($peer_row);
                // Compute the peer's key in the caller's collection
                $peer_key =
                    isset($params[self::PARAM_KEY_FN]) && is_callable($params[self::PARAM_KEY_FN])
                        ? $params[self::PARAM_KEY_FN]($peer, $r_row)
                        : $peer->$peer_pk;

                // Store the peer in the caller's collection
                $this->values[$peer_member_name][$peer_key] = $peer;
                // FIXME: this result is not reflecting the entire relationship. The peer may have more edges to
                // the caller's class besides the caller itself. However, for convenience and performance, we only
                // set the caller in the peer's collection.
                $peer->values[pluralize(camel_case_to_joined_lower(get_unqualified_class($this)))] = [
                    $this->$pkey => $this
                ];

                if ($has_join) {
                    foreach ($joined_param as $joined_classname) {
                        $joined_obj = new $joined_classname();
                        $unqualified_joined_classname = \get_unqualified_class($joined_obj);
                        if (!is_null_array($joined_values = $joined_obj->demux_column_names($row))) {
                            $joined_obj->update_with($joined_values);
                            $peer->values[camel_case_to_joined_lower($unqualified_joined_classname)] = $joined_obj;
                            $joined_obj->values[camel_case_to_joined_lower($unqualified_peerclass)] = $peer;
                        } else {
                            if ($is_join) {
                                throw new UnfulfilledJoinException(
                                    sprintf(
                                        '[%s::%s] Failed to fulfil a required join with table `%s`.',
                                        get_class($this),
                                        __FUNCTION__,
                                        $joined_obj->get_table_name()
                                    )
                                );
                            }
                            $peer->values[camel_case_to_joined_lower($unqualified_joined_classname)] = null;
                        }
                    }
                }

                // This is the new way to access relationship attributes
                $dict[$r_row[$peer_fkey]] = $r_row;

                // Remove known id columns to prevent clobbering relationship attributes
                unset($r_row[self::DEFAULT_PK_COLUMN_NAME]);
                unset($r_row[$fkey]);
                unset($r_row[$peer_fkey]);

                // Deprecated: store relationship attributes in the peer
                foreach ($r_row as $key => $value) {
                    $peer->values[$key] = $value;
                }
            }

            $ret = $r->among([$this], array_values($this->values[$peer_member_name]), [$this->values[$pkey] => $dict]);
        } else {
            // Unset previously set value
            unset($this->values[$peer_member_name]);
        }
        $conn->free_result();

        Db::close_connection($conn);

        return $ret;
    }

    /**
     *  @fn set_has_and_belongs_to_many($items, $params)
     *  @short Creates or updates many-to-many relationships between the receiver and the items passed as arguments.
     *  @param items An array of items. If they are not of the same class, the method will raise an exception.
     *  @param params An array of conditions. For the semantics, see find_all
     *  @return ret Handle to the relationships between the receiver and each one of the items
     *  @see find_all
     */
    public function set_has_and_belongs_to_many(array $items, array $params = []): ?array
    {
        $conn = Db::get_connection();

        $itemclasses = array_map(function ($item) {
            return get_class($item);
        }, $items);
        if (count(array_unique($itemclasses)) > 1) {
            throw new \Exception(sprintf('Mixed classes: %s', implode(', ', $itemclasses)));
        }

        // Normalize params to the form ['item:pk' => ['key1' => 'value1', 'key2' => 'value2', ...]]
        $items_count = count($items);
        $item = first($items);
        $pk_name = $this->get_primary_key_name();
        $pk_value = $this->$pk_name;
        // They should all be the same right?
        $other_pk_name = $item->get_primary_key_name();

        if (
            array_keys($params) != [$pk_value] ||
            array_diff(
                array_map(function ($other_item) use ($other_pk_name) {
                    return $other_item->$other_pk_name;
                }, $items),
                array_keys($params[$pk_value])
            )
        ) {
            $p = [];
            for ($i = 0; $i < $items_count; $i += 1) {
                $p[$items[$i]->$other_pk_name] = $params;
            }
            $params = [$pk_value => $p];
        }

        $itemclass = first($itemclasses);
        $update = false;
        $update_only = false;
        $item_pk_values = implode(
            ',',
            array_map(function ($item) use ($conn) {
                return "'" . $conn->escape($item->{$item->get_primary_key_name()}) . "'";
            }, $items)
        );
        if (
            $existing_rel = $this->has_and_belongs_to_many($itemclass, [
                'where_clause' => "`{$item->get_table_name()}`.`{$item->get_primary_key_name()}` IN ({$item_pk_values})"
            ])
        ) {
            $update = true;
            $existing_rr = $existing_rel[$pk_value];
            if (count($existing_rel) == $items_count) {
                $update_only = true;
            }
        }
        if (!$update_only) {
            $rel = Relationship::many_to_many(get_class($this), $itemclass)->among([$this], $items, $params);
            $rr = $rel[$pk_value];
        }

        $success = true;
        $ret = [];
        foreach ($items as $item) {
            $item_pk_value = $item->{$item->get_primary_key_name()};
            if ($update && array_key_exists($item_pk_value, $existing_rr)) {
                $r = $existing_rr[$item_pk_value];
            } else {
                $r = $rr[$item_pk_value];
            }
            $item_params = $params[$pk_value][$item_pk_value];
            foreach ($item_params as $key => $value) {
                $r->$key = $value;
            }
            $success = $success && $r->save();
            $ret[$item_pk_value] = $r;
        }

        Db::close_connection($conn);

        return $success ? $ret : null;
    }

    /**
     *  @fn count_has_and_belongs_to_many($class_or_table_name, $params)
     *  @short Loads the object network the receiver belongs to in a many-to-many relationship.
     *  @param class_or_table_name The name of the peer class or table.
     *  @param params An array of conditions. For the semantics, see find_all
     *  @return ret The number of peers
     *  @see find_all
     */
    public function count_has_and_belongs_to_many($class_or_table_name, $params = [])
    {
        $conn = Db::get_connection();

        try {
            // Assume class name and obtain table name
            $peerclass = $class_or_table_name;
            $peer = new $peerclass();
            $table_name = $peer->get_table_name();
        } catch (\Throwable $t) {
            // Assume table name and infer class name
            $table_name = $class_or_table_name;
            $peerclass = table_name_to_class_name($table_name);
            $peer = new $peerclass();
            trigger_error(
                sprintf(
                    '%s::%s was invoked with a table name instead of a class name. This behavior is deprecated and will be removed in a future milestone. Please refactor your code to use class names.',
                    get_class($this),
                    __FUNCTION__
                ),
                E_USER_DEPRECATED
            );
        }

        $pkey = $this->get_primary_key_name();
        $fkey = $this->get_foreign_key_name();
        $peer_pk = $peer->get_primary_key_name();
        $peer_fkey = $peer->get_foreign_key_name();

        $r = Relationship::many_to_many(get_called_class(), $peerclass);
        $relation_table = $r->get_table_name();

        $query = 'SELECT COUNT(*) FROM `{1}` JOIN `{2}` ON `{1}`.`{3}` = `{2}`.`{4}`';
        $is_join = !empty($params[self::PARAM_JOIN]);
        $is_maybe_join = !empty($params[self::PARAM_MAYBE_JOIN]);
        if ($is_join && $is_maybe_join) {
            throw new ParameterException(
                sprintf('[%s::%s] Only one of `join` and `join?` params is allowed.', get_class($this), __FUNCTION__)
            );
        }
        $has_join = $is_join || $is_maybe_join;
        $prepare_join_args = [];
        if ($has_join) {
            $joined_param = $is_maybe_join ? $params[self::PARAM_MAYBE_JOIN] : $params[self::PARAM_JOIN];
            if (!is_array($joined_param)) {
                $joined_param = [$joined_param];
            }
            $i = 0;
            foreach ($joined_param as $joined_classname) {
                $joined_obj = new $joined_classname();
                $query .= $is_maybe_join ? ' LEFT OUTER JOIN ' : ' JOIN ';

                if ($joined_obj->has_column($peer_fkey)) {
                    $query .= sprintf('`{%d}` ON `{2}`.`{4}` = `{%d}`.`{3}`', 9 + $i, 9 + $i);
                } elseif ($peer->has_column($joined_obj->get_foreign_key_name())) {
                    $query .= sprintf('`{%d}` ON `{2}`.`{%d}` = `{%d}`.`{%d}`', 9 + $i, 11 + $i, 9 + $i, 10 + $i);
                } elseif ($r->has_column($joined_obj->get_foreign_key_name())) {
                    $query .= sprintf('`{%d}` ON `{1}`.`{%d}` = `{%d}`.`{%d}`', 9 + $i, 11 + $i, 9 + $i, 10 + $i);
                }
                $prepare_join_args = array_merge($prepare_join_args, [
                    $joined_obj->get_table_name(),
                    $joined_obj->get_primary_key_name(),
                    $joined_obj->get_foreign_key_name()
                ]);
                $i += 3;
            }
        }

        $query .=
            " WHERE (`{1}`.`{5}` = '{6}'" .
            (array_key_exists(self::PARAM_WHERE_CLAUSE, $params) ? ' AND ' . $params[self::PARAM_WHERE_CLAUSE] : '') .
            ')';

        $conn->prepare(
            $query,
            $relation_table, // 1
            $table_name, // 2
            $peer_fkey, // 3
            $peer_pk, // 4
            $fkey, // 5
            $this->values[$pkey], // 6
            // Leaving 7, 8 as gap for symmetry and interoperability with has_and_belongs_to_many
            null, // 7
            null, // 8
            ...$prepare_join_args
        );
        $conn->exec();

        $ret = first($conn->fetch_assoc());

        $conn->free_result();

        Db::close_connection($conn);

        return $ret;
    }

    /**
     *  @fn has_one($class_or_table_name)
     *  @short Loads the child of the receiver in a one-to-one relationship.
     *  @param class_or_table_name The name of the child class or table.
     *  @param params An array of conditions. For the semantics, see find_all
     *  @return ret Handle to the relationship between the receiver class and the child class
     *  @see find_all
     */
    public function has_one($class_or_table_name, $params = [])
    {
        try {
            // Assume class name and obtain table name
            $childclass = $class_or_table_name;
            $child = new $childclass();
            $unqualified_childclass = get_unqualified_class($child);
            $table_name = $child->get_table_name();
        } catch (\Error $e) {
            die($e->getMessage());
        } catch (\Throwable $t) {
            // Assume table name and infer class name
            $table_name = $class_or_table_name;
            $childclass = $unqualified_childclass = table_name_to_class_name($table_name);
            $child = new $childclass();
            trigger_error(
                sprintf(
                    '%s::%s was invoked with a table name instead of a class name. This behavior is deprecated and will be removed in a future milestone. Please refactor your code to use class names.',
                    get_class($this),
                    __FUNCTION__
                ),
                E_USER_DEPRECATED
            );
        }

        $fkey = $this->get_foreign_key_name();
        $children = $child->find_all([
            self::PARAM_WHERE_CLAUSE =>
                "`{$fkey}` = '{$this->values[$this->primary_key]}'" .
                (array_key_exists(self::PARAM_WHERE_CLAUSE, $params)
                    ? ' AND ' . $params[self::PARAM_WHERE_CLAUSE]
                    : ''),
            // Do not limit results in strict mode, so we can raise if we get more than one
            'limit' => isset($params[self::PARAM_STRICT]) ? null : 1
        ]);
        if (is_array($children) && count($children) > 0) {
            if (isset($params[self::PARAM_STRICT]) && count($children) > 1) {
                throw new RelationshipCardinalityException(
                    sprintf('Only one child expected, but found %d', count($children))
                );
            }
            $child = first($children);
            $child->values[camel_case_to_joined_lower(get_unqualified_class($this))] = $this;
            $child_member_name = isset($params[self::PARAM_AS])
                ? $params[self::PARAM_AS]
                : camel_case_to_joined_lower($unqualified_childclass);
            $this->values[$child_member_name] = $child;

            return Relationship::one_to_one(get_called_class(), $childclass)->between($this, $child);
        } else {
            // Unset previously set value
            unset($this->values[camel_case_to_joined_lower($unqualified_childclass)]);
        }
        return false;
    }

    /**
     *  Finder methods
     */

    /**
     *  @fn find_by_query($query)
     *  @short Returns an array of model objects by executing a custom SELECT query.
     *  @details This is a powerful instance method to retrieve objects from the database with a custom query.
     *  You can, among other things, do LEFT JOIN queries here.
     *  @param query The SELECT query to fetch objects.
     */
    public function find_by_query($query)
    {
        $conn = Db::get_connection();

        $ret = null;

        $conn->prepare($query);
        $conn->exec();
        if ($conn->num_rows() > 0) {
            $classname = get_class($this);
            $results = [];
            while ($row = $conn->fetch_assoc()) {
                $obj = new $classname();
                $obj->find_by_id($row[$this->primary_key]);
                $results[] = $obj;
            }
            $ret = $results;
        }
        $conn->free_result();

        Db::close_connection($conn);

        return $ret;
    }

    /**
     *  @fn find_all($params)
     *  @short Returns an array of model objects that satisfy the requirements expressed in the <tt>params</tt> argument.
     *  @details This method lets you find all objects of this class that satisfy a custom set of requirements, which you
     *  can express by setting the following keys of the <tt>params</tt> argument:
     *  @li <tt>where_clause</tt> You can express a custom SQL WHERE expression here (e.g. `date` < '2008-05-01')
     *  @li <tt>order_by</tt> You can express a custom SQL ORDER BY expression here (e.g. `date` DESC)
     *  @li <tt>limit</tt> You can express a custom limit for the returned results.
     *  @li <tt>start</tt> You can express a custom start for the returned results.
     *  Additionally, the caller can pass a class name as value of the <tt>join</tt> key, in order to perform a JOIN query
     *  to return an associated model object. Currently, only 1:1 relationships are supported.
     *  @param params An array of parameters for the underlying SQL query.
     */
    function find_all($params = [])
    {
        $conn = Db::get_connection();

        if (empty($params[self::PARAM_WHERE_CLAUSE])) {
            $params[self::PARAM_WHERE_CLAUSE] = '1';
        }
        if (empty($params[self::PARAM_ORDER_BY])) {
            $params[self::PARAM_ORDER_BY] = "`{$this->get_table_name()}`.`{$this->get_primary_key_name()}` ASC";
        }
        if (empty($params[self::PARAM_LIMIT])) {
            $params[self::PARAM_LIMIT] = 999;
        }
        if (empty($params[self::PARAM_START])) {
            $params[self::PARAM_START] = 0;
        }

        $ret = null;

        $is_join = !empty($params[self::PARAM_JOIN]);
        $is_maybe_join = !empty($params[self::PARAM_MAYBE_JOIN]);
        if ($is_join && $is_maybe_join) {
            throw new ParameterException(
                sprintf('[%s::%s] Only one of `join` and `join?` params is allowed.', get_class($this), __FUNCTION__)
            );
        }
        $has_join = $is_join || $is_maybe_join;
        if ($has_join) {
            $joined_param = $is_maybe_join ? $params[self::PARAM_MAYBE_JOIN] : $params[self::PARAM_JOIN];
            if (!is_array($joined_param)) {
                $joined_param = [$joined_param];
            }
            $query = 'SELECT {4} FROM `{1}`';
            $prepare_join_args = [];
            $prepare_join_columns = $this->get_column_names_for_query(true);
            $i = 0;
            foreach ($joined_param as $joined_classname) {
                $joined_obj = new $joined_classname();
                $unqualified_joined_classname = \get_unqualified_class($joined_obj);
                $query .= $is_maybe_join ? ' LEFT OUTER JOIN ' : ' JOIN ';
                $prepare_join_args = array_merge($prepare_join_args, [
                    $joined_obj->get_table_name(), // 5
                    $joined_obj->get_primary_key_name(), // 6
                    $joined_obj->get_foreign_key_name() // 7
                ]);
                $prepare_join_columns = array_merge(
                    $prepare_join_columns,
                    $joined_obj->get_column_names_for_query(true)
                );
                if (
                    $joined_obj->has_column($this->get_foreign_key_name()) &&
                    // Edge case: this model's foreign key name is the joined object's primary key
                    $this->get_foreign_key_name() != $joined_obj->get_primary_key_name()
                ) {
                    $query .= sprintf('`{%d}` ON `{1}`.`{2}` = `{%d}`.`{3}`', 5 + $i, 5 + $i);
                } elseif ($this->has_column($joined_obj->get_foreign_key_name())) {
                    $query .= sprintf('`{%d}` ON `{1}`.`{%d}` = `{%d}`.`{%d}`', 5 + $i, 7 + $i, 5 + $i, 6 + $i);
                } else {
                    throw new MissingForeignKeyException(
                        sprintf(
                            '[%s::%s] Failed to find a foreign key column `%s` in table `%s` or `%s` in table `%s`.',
                            get_class($this),
                            __FUNCTION__,
                            $this->get_foreign_key_name(),
                            $joined_obj->get_table_name(),
                            $joined_obj->get_foreign_key_name(),
                            $this->get_table_name()
                        )
                    );
                }
                $i += 3;
            }
            $query .= " WHERE ({$params[self::PARAM_WHERE_CLAUSE]}) ORDER BY {$params[self::PARAM_ORDER_BY]} LIMIT {$params[self::PARAM_START]}, {$params[self::PARAM_LIMIT]}";
            $conn->prepare(
                $query,
                $this->get_table_name(), // 1
                $this->get_primary_key_name(), // 2
                $this->get_foreign_key_name(), // 3
                implode(', ', $prepare_join_columns), // 4
                ...$prepare_join_args
            );
        } else {
            $conn->prepare(
                "SELECT * FROM `{1}` WHERE ({$params[self::PARAM_WHERE_CLAUSE]}) ORDER BY {$params[self::PARAM_ORDER_BY]} LIMIT {$params[self::PARAM_START]}, {$params[self::PARAM_LIMIT]}",
                $this->get_table_name()
            );
        }
        $conn->exec();
        if ($conn->num_rows() > 0) {
            $classname = get_class($this);
            $unqualified_classname = get_unqualified_class($this);
            $results = [];
            while ($row = $conn->fetch_assoc()) {
                $obj = new $classname($has_join ? $this->demux_column_names($row) : $row);
                $results[] = $obj;

                if ($has_join) {
                    foreach ($joined_param as $joined_classname) {
                        $joined_obj = new $joined_classname();
                        $unqualified_joined_classname = \get_unqualified_class($joined_obj);
                        if (!is_null_array($joined_values = $joined_obj->demux_column_names($row))) {
                            $joined_obj->update_with($joined_values);
                            $obj->values[camel_case_to_joined_lower($unqualified_joined_classname)] = $joined_obj;
                            $joined_obj->values[camel_case_to_joined_lower($unqualified_classname)] = $obj;
                        } else {
                            if ($is_join) {
                                throw new UnfulfilledJoinException(
                                    sprintf(
                                        '[%s::%s] Failed to fulfil a required join with table `%s`.',
                                        get_class($this),
                                        __FUNCTION__,
                                        $joined_obj->get_table_name()
                                    )
                                );
                            }
                            $obj->values[camel_case_to_joined_lower($unqualified_joined_classname)] = null;
                        }
                    }
                }
            }
            $ret = $results;
        }
        $conn->free_result();

        Db::close_connection($conn);

        return $ret;
    }

    /**
     *  @fn find_one($params)
     *  @short Returns a single model object that satisfies the requirements expressed in the <tt>params</tt> argument.
     *  @details This method lets you find a single object that satisfies a custom set of requirements, which you
     *  can express by setting the following keys of the <tt>params</tt> argument:
     *  @li <tt>where_clause</tt> You can express a custom SQL WHERE expression here (e.g. `date` < '2008-05-01')
     *  @li <tt>order_by</tt> You can express a custom SQL ORDER BY expression here (e.g. `date` DESC)
     *  @li <tt>start</tt> You can express a custom start for the returned results.
     *  This method behaves like <tt>find_all()</tt>, except the return value is a single object instead of an array,
     *  and the <tt>limit</tt> key of the <tt>params</tt> argument is implicitly set to 1.
     *  If no model object satisfies the requirements, this method returns null.
     *  @param params An array of parameters for the underlying SQL query.
     *  @return ret Model object satisfying the requirements, or null
     *  @see find_all
     */
    function find_one($params = [])
    {
        if ($ret = $this->find_all(array_merge($params, ['limit' => 1]))) {
            return first($ret);
        }
        return null;
    }

    /**
     *  @fn find($id, $classname)
     *  @short Returns an object whose primary key value is <tt>id</tt>.
     *  @details This method historically accepts a second argument to explicitly reference the name of the ActiveRecord subclass in order to
     *  create the right object with older PHP versions. This is now deprecated as no longer necessary.
     *  @param id The value of the primary key.
     *  @param classname The name of the subclass to apply this static method to.
     *  @return ret Model object with the requested primary key, or null
     */
    static function find($id, $classname = 'ActiveRecord')
    {
        if ($classname != 'ActiveRecord') {
            trigger_error(
                sprintf(
                    "%s::%s was invoked with a second argument '%s'. This is deprecated and will be removed in a future milestone. Please refactor your code to remove the second argument.",
                    get_called_class(),
                    __FUNCTION__,
                    $classname
                ),
                E_USER_DEPRECATED
            );
        } else {
            $classname = get_called_class();
        }
        if (Config::get('OBJECT_POOL_ENABLED')) {
            $obj = self::_get_from_pool($classname, $id);
            if ($obj) {
                return $obj;
            }
        }
        $obj = new $classname();
        if ($obj->find_by_id($id)) {
            return $obj;
        }
        return null;
    }

    /**
     *  @fn find_by_id($id)
     *  @short Populates an object with the values of the DB row whose primary key value is <tt>id</tt>.
     *  @details This instance method populates the receiver object with the contents of the DB row whose
     *  primary key is <tt>id</tt>.
     *  @param id The primary key of the desired DB row.
     *  @return This method returns TRUE if such row exists, FALSE otherwise.
     */
    public function find_by_id($id)
    {
        $conn = Db::get_connection();

        $ret = false;

        $conn->prepare(
            "SELECT * FROM `{1}` WHERE `{$this->primary_key}` = '{2}' LIMIT 1",
            $this->get_table_name(),
            $id
        );
        $conn->exec();
        if ($conn->num_rows() > 0) {
            $classname = get_class($this);
            $columns = $this->get_column_names();
            $values = $conn->fetch_assoc();
            foreach ($columns as $column) {
                $this->values[$column] = $this->validate_field($column, $values[$column]);
            }
            self::_add_to_pool($classname, $id, $this);

            $ret = true;
        }

        Db::close_connection($conn);

        return $ret;
    }

    /**
     *  @fn count_all($params)
     *  @short Returns the count of model objects that satisfy the requirements expressed in the <tt>params</tt> argument.
     *  @details This method lets you count all objects of this class that satisfy a custom set of requirements, which you
     *  can express by setting the following keys of the <tt>params</tt> argument:
     *  @li <tt>where_clause</tt> You can express a custom SQL WHERE expression here (e.g. `date` < '2008-05-01')
     *  @param params An array of parameters for the underlying SQL query.
     *  @return ret Count of model objects satisfying the requirements
     */
    public function count_all($params = [])
    {
        $conn = Db::get_connection();

        $ret = 0;

        if (empty($params[self::PARAM_WHERE_CLAUSE])) {
            $params[self::PARAM_WHERE_CLAUSE] = '1';
        }
        $is_join = !empty($params[self::PARAM_JOIN]);
        $is_maybe_join = !empty($params[self::PARAM_MAYBE_JOIN]);
        if ($is_join && $is_maybe_join) {
            throw new ParameterException(
                sprintf('[%s::%s] Only one of `join` and `join?` params is allowed.', get_class($this), __FUNCTION__)
            );
        }
        $has_join = $is_join || $is_maybe_join;
        if ($has_join) {
            $joined_param = $is_maybe_join ? $params[self::PARAM_MAYBE_JOIN] : $params[self::PARAM_JOIN];
            if (!is_array($joined_param)) {
                $joined_param = [$joined_param];
            }
            $prepare_join_args = [];
            $prepare_join_columns = $this->get_column_names_for_query(true);
            $query = 'SELECT COUNT(*) FROM `{1}`';
            $i = 0;
            foreach ($joined_param as $joined_classname) {
                $joined_obj = new $joined_classname();
                $query .= $is_maybe_join ? ' LEFT OUTER JOIN ' : ' JOIN ';
                $prepare_join_columns = array_merge(
                    $prepare_join_columns,
                    $joined_obj->get_column_names_for_query(true)
                );
                $prepare_join_args = array_merge($prepare_join_args, [
                    $joined_obj->get_table_name(), // 4
                    $joined_obj->get_primary_key_name(), // 5
                    $joined_obj->get_foreign_key_name() // 6,
                ]);
                if ($joined_obj->has_column($this->get_foreign_key_name())) {
                    $query .= sprintf('`{%d}` ON `{1}`.`{2}` = `{%d}`.`{3}`', 5 + $i, 5 + $i);
                } elseif ($this->has_column($joined_obj->get_foreign_key_name())) {
                    $query .= sprintf('`{%d}` ON `{1}`.`{%d}` = `{%d}`.`{%d}`', 5 + $i, 7 + $i, 5 + $i, 6 + $i);
                } else {
                    throw new MissingForeignKeyException(
                        sprintf(
                            '[%s::%s] Failed to find a foreign key column `%s` in table `%s` or `%s` in table `%s`.',
                            get_class($this),
                            __FUNCTION__,
                            $this->get_foreign_key_name(),
                            $joined_obj->get_table_name(),
                            $joined_obj->get_foreign_key_name(),
                            $this->get_table_name()
                        )
                    );
                }
                $i += 3;
            }
            $query .= " WHERE ({$params[self::PARAM_WHERE_CLAUSE]})";
            $conn->prepare(
                $query,
                $this->get_table_name(), // 1
                $this->get_primary_key_name(), // 2
                $this->get_foreign_key_name(), // 3
                implode(', ', $prepare_join_columns),
                ...$prepare_join_args
            );
        } else {
            $conn->prepare(
                "SELECT COUNT(*) FROM `{1}` WHERE ({$params[self::PARAM_WHERE_CLAUSE]})",
                $this->get_table_name()
            );
        }
        $result = $conn->exec();

        $ret = (int) first($conn->fetch_array());

        $conn->free_result();

        Db::close_connection($conn);

        return $ret;
    }

    protected function wrap_value_for_query($key, $value, $conn)
    {
        if (is_null($value)) {
            return 'NULL';
        }
        $classname = get_class($this);
        $column_info = self::_get_column_info($classname);
        $info = array_find($column_info, function ($info) use ($key) {
            return $info['Field'] === $key;
        });
        preg_match('/([a-z]+)(\((\d+)\))?/', $info['Type'], $matches);
        [, $type] = $matches;
        switch ($type) {
            case 'int':
            case 'mediumint':
            case 'smallint':
            case 'tinyint':
                return $conn->escape($value);
        }
        return "'{$conn->escape($value)}'";
    }

    /**
     * @fn ignore
     * @short Convenience method to set the <code>_ignore</code> flag in a streaming style
     */
    public function ignore(): self
    {
        $this->_ignore = true;
        return $this;
    }

    /**
     *  @fn save
     *  @short Requests the receiver to save its data in the bound table.
     *  @details This method has two distinct effects. If called on an object fetched
     *  from the table, it performs an <tt>UPDATE</tt> SQL statement to update the
     *  table data to the new values. If called on an object created programmatically, it
     *  performs an <tt>INSERT</tt> SQL statement, and sets the object's primary key
     *  value to the value resulting by the insert.
     *  @return This method returns TRUE if the object has been saved successfully.
     */
    public function save()
    {
        if ($this->volatile) {
            trigger_error(
                sprintf(
                    '[%s::%s] This model object is volatile and cannot be saved.',
                    get_called_class(),
                    __FUNCTION__
                ),
                E_USER_NOTICE
            );
            return;
        }

        $conn = Db::get_connection();

        $columns = $this->get_column_names();
        $ret = false;
        $nonempty = [];

        $this->validate(true);

        for ($i = 0; $i < count($columns); $i++) {
            if (
                // Do not set the primary key unless we're creating a new row
                ($columns[$i] != $this->get_primary_key_name() || $this->_force_create) &&
                // Exclude read-only columns
                !in_array($columns[$i], get_called_class()::READONLY_COLUMNS) &&
                // Exclude empty columns
                $this->values &&
                array_key_exists($columns[$i], $this->values) &&
                (isset($this->values[$columns[$i]]) || is_null($this->values[$columns[$i]]))
            ) {
                $nonempty[] = $columns[$i];
            }
        }

        if (!empty($this->values[$this->get_primary_key_name()]) && !isset($this->_force_create)) {
            $query = 'UPDATE `{1}` SET ';
            for ($i = 0; $i < count($nonempty); $i++) {
                if ($i > 0) {
                    $query .= ', ';
                }
                $query .= "`{$nonempty[$i]}` = {$this->wrap_value_for_query(
                    $nonempty[$i],
                    $this->values[$nonempty[$i]],
                    $conn
                )}";
            }
            $query .= " WHERE `{$this->get_primary_key_name()}` = '{2}' LIMIT 1";
            $conn->prepare($query, $this->get_table_name(), $this->values[$this->get_primary_key_name()]);
            $conn->exec();
            $ret = true;
        } else {
            $query =
                (isset($this->_ignore)
                    ? get_called_class()::SQL_COMMAND_INSERT_IGNORE
                    : get_called_class()::SQL_COMMAND_INSERT) . ' INTO `{1}` (';
            for ($i = 0; $i < count($nonempty); $i++) {
                $query .= "`{$nonempty[$i]}`";
                if ($i < count($nonempty) - 1) {
                    $query .= ', ';
                }
            }
            $query .= ') VALUES (';
            for ($i = 0; $i < count($nonempty); $i++) {
                if ($i > 0) {
                    $query .= ', ';
                }
                $query .= $this->wrap_value_for_query($nonempty[$i], $this->values[$nonempty[$i]], $conn);
            }
            $query .= ')';
            $conn->prepare($query, $this->get_table_name());
            $conn->exec();
            $insert_id = $conn->insert_id();
            if ($insert_id !== 0) {
                $this->values[self::$actual_primary_key_names[get_called_class()]] = $insert_id;
            }
            if ($conn->affected_rows() > 0) {
                $ret = true;
            }
        }

        Db::close_connection($conn);

        return $ret;
    }

    /**
     *  @fn delete($optimize)
     *  @short Deletes an object's database counterpart.
     *  @details This method performs a <tt>DELETE</tt> SQL statement on the
     *  table bound to the receiver's class, requesting the deletion of the object whose
     *  primary key is equal to the receiver's primary key value. If the object has been
     *  created programmatically and lacks a primary key value, this method has no effect.
     *  @param bool optimize Set to <tt>true</tt> if you want the table to be optimized after deletion.
     */
    public function delete($optimize = false)
    {
        $ret = false;

        if ($this->volatile) {
            trigger_error(
                sprintf(
                    '[%s::%s] This model object is volatile and cannot be deleted.',
                    get_called_class(),
                    __FUNCTION__
                ),
                E_USER_NOTICE
            );
            return $ret;
        }

        if (!empty($this->values[$this->primary_key])) {
            $conn = Db::get_connection();

            $conn->prepare(
                "DELETE FROM `{1}` WHERE `{$this->primary_key}` = '{2}' LIMIT 1",
                $this->get_table_name(),
                $this->values[$this->primary_key]
            );
            $conn->exec();
            if ($conn->affected_rows() > 0) {
                $ret = true;
            }

            self::_delete_from_pool(get_called_class(), $this->values[$this->primary_key]);

            // Clean up
            if ($optimize) {
                $conn->prepare('OPTIMIZE TABLE `{1}`', $this->get_table_name());
                $conn->exec();
            }

            Db::close_connection($conn);
        }

        return $ret;
    }

    protected function validate($raise = false)
    {
        if (!$this->values) {
            return;
        }

        $columns = $this->get_column_names();

        foreach ($columns as $column) {
            if (
                // Do not set the primary key unless we're creating a new row
                ($column != $this->get_primary_key_name() || $this->_force_create) &&
                // Exclude read-only columns
                !in_array($column, get_called_class()::READONLY_COLUMNS) &&
                // Exclude empty columns
                $this->values &&
                array_key_exists($column, $this->values) &&
                (isset($this->values[$column]) || is_null($this->values[$column]))
            ) {
                $this->values[$column] = $this->validate_field($column, $this->values[$column], $raise);
            }
        }
    }

    protected function validate_field($key, $value, $raise = false)
    {
        $classname = get_class($this);
        $column_info = self::_get_column_info($classname);
        $info = array_find($column_info, function ($info) use ($key) {
            return $info['Field'] === $key;
        });

        $type = 'unknown';
        $ret = null;
        if (!$info) {
            // No info, return value as-is
            $ret = $value;
        } else {
            $nullable = $info['Null'] === 'YES';

            if (is_null($value) && !$nullable) {
                if ($raise) {
                    throw new FieldValidationException(
                        sprintf("%s: Attempt to null the field '%s' but it is not nullable", get_called_class(), $key)
                    );
                }
                $ret = null;
            } else {
                preg_match('/([a-z]+)(\((.+)\))?/', $info['Type'], $matches);
                [, $type] = $matches;

                switch ($type) {
                    case 'enum':
                        $possible_values = array_map(function ($value) {
                            return trim($value, '\'');
                        }, explode(',', $matches[3]));
                        if (!(is_null($value) || in_array($value, $possible_values))) {
                            if ($raise) {
                                throw new FieldValidationException(
                                    sprintf(
                                        "%s: Attempt to set the field '%s' to a value with incorrect type. Expected '%s(%s)' but found: '%s(%s)'",
                                        get_called_class(),
                                        $key,
                                        $type,
                                        $matches[3],
                                        gettype($value),
                                        var_export($value, true)
                                    )
                                );
                            }
                            $ret = null;
                        } else {
                            $ret = $value;
                        }
                        break;
                    case 'int':
                    case 'mediumint':
                    case 'smallint':
                    case 'tinyint':
                        $max_length = (int) $matches[3];
                        if ($raise && !is_null($value) && !is_int($value)) {
                            throw new FieldValidationException(
                                sprintf(
                                    "%s: Attempt to set the field '%s' to a value with incorrect type. Expected '%s(%d)' but found: '%s'",
                                    get_called_class(),
                                    $key,
                                    $type,
                                    $max_length,
                                    gettype($value)
                                )
                            );
                        }
                        $ret = is_null($value) || $value === '' ? null : (int) $value;
                        break;
                    case 'decimal':
                    case 'float':
                        if ($raise && !is_null($value) && !is_float($value) && !is_int($value)) {
                            throw new FieldValidationException(
                                sprintf(
                                    "%s: Attempt to set the field '%s' to a value with incorrect type. Expected 'float' but found: '%s'",
                                    get_called_class(),
                                    $key,
                                    gettype($value)
                                )
                            );
                        }
                        $ret = is_null($value) ? null : (float) $value;
                        break;
                    default:
                        $ret = $value;
                }
            }
        }
        if ($type != 'enum' && $value !== '' && $ret != $value) {
            trigger_error(
                sprintf(
                    "Expected %s::%s('%s', '%s') to return: '%s' of type '%s' but got: %s.",
                    get_class($this),
                    __FUNCTION__,
                    $key,
                    $value,
                    $value,
                    $type,
                    var_export($ret, true)
                ),
                E_USER_NOTICE
            );
        }

        return $ret;
    }

    /**
     *  @fn relative_url
     *  @short Provides a relative URL that will be used by the <tt>permalink</tt> public method.
     *  @details Subclassers that wish to provide custom permalinks for objects should override this method.
     *  You should return the URL portion after the <tt>APPLICATION_ROOT</tt> part only.
     */
    protected function relative_url()
    {
        return '';
    }

    /**
     *  @fn permalink($relative)
     *  @short Provides a unique permalink URL for the receiver object.
     *  @details Subclassers that wish to provide custom permalinks for objects should not override this method.
     *  Override the <tt>relative_url</tt> method instead.
     *  @param relative <tt>TRUE</tt> if the permalink should not contain the protocol and domain part of the URL, <tt>FALSE</tt> if you
     *  want them.
     */
    public function permalink($relative = true)
    {
        $relative_url = $this->relative_url();
        return $relative
            ? sprintf('%s%s', APPLICATION_ROOT, $relative_url)
            : sprintf(
                '%s://%s%s%s',
                isset($_SERVER['HTTPS']) && !empty($_SERVER['HTTPS']) ? 'https' : 'http',
                $_SERVER['HTTP_HOST'],
                APPLICATION_ROOT,
                $relative_url
            );
    }

    /**
     * @fn as($superclass)
     * @short Poses as one of the superclasses
     * @details Call this method to pose an instance of this class as a superclass.
     * The method throws if <tt>$superclass</tt> is not a valid superclass.
     * @param $superclass The superclass
     */
    public function as($superclass)
    {
        if (is_subclass_of(get_class($this), $superclass)) {
            return new $superclass($this->values);
        }
        throw new BadCastException(
            sprintf(
                '[%s::%s] Attempted to cast an instance of %s to %s but it is not a valid superclass.',
                get_class($this),
                __FUNCTION__,
                get_class($this),
                $superclass
            )
        );
    }

    /*
        function __call($method, $args)
        {
            echo "Unknown call of $method with arguments " . var_export($args, true);
        }
        */

    /**
     *  @fn __set($key, $value)
     *  @short Magic method to set the value of a property.
     *  @param key The key of the property.
     *  @param value The value of the property.
     */
    public function __set($key, $value)
    {
        if ($this->has_column($key)) {
            $this->values[$key] = $this->validate_field($key, $value, true);
        } else {
            $this->$key = $value;
        }
    }

    /**
     *  @fn __get($key)
     *  @short Magic method to get the value of a property.
     *  @param key The key of the desired property.
     */
    public function __get($key)
    {
        if (in_array($key, get_called_class()::WRITEONLY_COLUMNS)) {
            return '***';
        }
        if ($this->values !== null && array_key_exists($key, $this->values)) {
            $value = $this->values[$key];
        } elseif (property_exists($this, $key)) {
            $value = $this->$key;
        } else {
            $value = null;
        }
        return $this->validate_field($key, $value);
    }

    /**
     *  @fn __isset($key)
     *  @short Magic method to determine if a property exists.
     *  @param key The key to test.
     */
    public function __isset($key)
    {
        if (!(isset($this->values) && !empty($this->values))) {
            return false;
        }
        if (array_key_exists($key, $this->values)) {
            return true;
        }
        if (property_exists($this, $key)) {
            return true;
        }
        return false;
    }

    /**
     *  @fn __unset($key)
     *  @short Magic method to unset a property.
     *  @param key The key to unset.
     */
    public function __unset($key)
    {
        if (!(isset($this->values) && !empty($this->values))) {
            return;
        }
        if (array_key_exists($key, $this->values)) {
            unset($this->values[$key]);
        } elseif (property_exists($this, $key)) {
            unset($this->key);
        }
    }

    /**
     *  @fn __debugInfo()
     *  @short Magic method to print debug information about an instance.
     *  @return an array of key/value pairs representing the instance's properties.
     */
    public function __debugInfo()
    {
        $debug_info = [];
        foreach ($this->get_column_names() as $column) {
            if (in_array($column, get_called_class()::WRITEONLY_COLUMNS)) {
                $debug_info[$column] = '***';
            } elseif (isset($this->values[$column])) {
                $debug_info[$column] = is_null($this->values[$column]) ? 'NULL' : $this->values[$column];
            }
        }
        return $debug_info;
    }

    /**
     *  @fn _set_initialized($classname, $initialized)
     *  @short Marks the class <tt>classname</tt> as initialized.
     *  @details This method allows ActiveRecord to keep track of what subclasses have already been
     *  initialized by inspectioning the bound database table schema, whithout the need for a per-class
     *  initialization method.
     *  @param classname The name of the class that should be marked as initialized
     *  @param initialized <tt>TRUE</tt> if the class should be considered initialized, <tt>FALSE</tt> otherwise.
     */
    private static function _set_initialized($classname, $initialized)
    {
        self::$class_initialized[$classname] = $initialized;
    }

    /**
     *  @fn _is_initialized($classname)
     *  @short Tells whether the class <tt>classname</tt> has already been initialized.
     *  @param classname The name of the class that you want to inspect.
     *  @return <tt>TRUE</tt> if the class has been initialized, <tt>FALSE</tt> otherwise.
     */
    private static function _is_initialized($classname)
    {
        if (!isset(self::$class_initialized[$classname])) {
            return false;
        }
        return self::$class_initialized[$classname];
    }

    /**
     *  @fn _set_columns($classname, $cols)
     *  @short Stores the columns for the desired class.
     *  @param classname Name of the class for the desired object.
     *  @param cols The columns of the model object.
     */
    private static function _set_columns($classname, $cols)
    {
        self::$columns[$classname] = $cols;
    }

    /**
     *  @fn _get_columns($classname)
     *  @short Returns the columns for the desired class.
     *  @param classname Name of the class for the desired object.
     */
    private static function _get_columns($classname)
    {
        if (!isset(self::$class_initialized[$classname])) {
            return null;
        }
        return self::$columns[$classname];
    }

    /**
     *  @fn _set_column_info($classname, $info)
     *  @short Stores column info for the desired class.
     *  @param classname Name of the class for the desired object.
     *  @param info The info of the model object.
     */
    private static function _set_column_info($classname, $info)
    {
        self::$column_info[$classname] = $info;
    }

    /**
     *  @fn _get_column_info($classname)
     *  @short Returns column info for the desired class.
     *  @param classname Name of the class for the desired object.
     */
    private static function _get_column_info($classname)
    {
        if (!isset(self::$class_initialized[$classname])) {
            return null;
        }
        return self::$column_info[$classname];
    }

    protected static function get_cache_key(string $classname, $id)
    {
        return sprintf('emerails:%s:%s', camel_case_to_joined_lower($classname), $id);
    }

    /**
     *  @fn _add_to_pool($classname, $id, $obj)
     *  @short Adds an object to the object pool.
     *  @param classname Name of the class for the desired object.
     *  @param id Primary key value for the desired object.
     *  @param obj The object to add to the pool.
     */
    private static function _add_to_pool($classname, $id, $obj)
    {
        if (!Config::get('OBJECT_POOL_ENABLED')) {
            return false;
        }
        if (!isset(self::$object_pool[$classname])) {
            self::$object_pool[$classname] = [];
        }
        self::$object_pool[$classname][$id] = $obj;
        // apcu_store(self::get_cache_key($classname, $id), $obj);
    }

    /**
     *  @fn _get_from_pool($classname, $id)
     *  @short Retrieves an object from the object pool.
     *  @param classname Name of the class for the desired object.
     *  @param id Primary key value for the desired object.
     */
    private static function _get_from_pool($classname, $id, &$success = null)
    {
        if (!Config::get('OBJECT_POOL_ENABLED')) {
            return false;
        }
        return array_key_exists($classname, self::$object_pool) && array_key_exists($id, self::$object_pool[$classname])
            ? self::$object_pool[$classname][$id]
            : null;
        // return apcu_fetch(self::get_cache_key($classname, $id), $success);
    }

    /**
     *  @fn _delete_from_pool($classname, $id)
     *  @short Deletes an object from the object pool.
     *  @param classname Name of the class for the desired object.
     *  @param id Primary key value for the desired object.
     */
    private static function _delete_from_pool($classname, $id)
    {
        if (!Config::get('OBJECT_POOL_ENABLED')) {
            return false;
        }
        unset(self::$object_pool[$classname][$id]);
        // apcu_delete(self::get_cache_key($classname, $id));
    }

    /**
     *  @fn _purge_pool($classname)
     *  @short Deletes the object pool for a classname.
     *  @param classname Name of the class to purge.
     */
    public static function _purge_pool($classname)
    {
        unset(self::$object_pool[$classname]);
    }

    public static function get_pool_stats($classname)
    {
        $count = isset(self::$object_pool[$classname]) ? count(self::$object_pool[$classname]) : 0;
        return ['count' => $count];
    }

    public function as_sql(string $command = self::SQL_COMMAND_INSERT): string
    {
        $conn = Db::get_connection();

        $columns = $this->get_column_names();
        $nonempty = [];

        for ($i = 0; $i < count($columns); $i++) {
            if (
                // Do not overwrite the primary key
                $columns[$i] != $this->get_primary_key_name() &&
                // Exclude empty columns
                $this->values &&
                array_key_exists($columns[$i], $this->values) &&
                (isset($this->values[$columns[$i]]) || is_null($this->values[$columns[$i]]))
            ) {
                $nonempty[] = $columns[$i];
            }
        }

        $ret = '';
        switch ($command) {
            case self::SQL_COMMAND_INSERT:
            case self::SQL_COMMAND_INSERT_IGNORE:
                $ret = $command . ' INTO `' . $this->get_table_name() . '` (';
                for ($i = 0; $i < count($nonempty); $i += 1) {
                    if ($i > 0) {
                        $ret .= ', ';
                    }
                    $ret .= '`' . $nonempty[$i] . '`';
                }
                $ret .= ') VALUES (';
                for ($i = 0; $i < count($nonempty); $i += 1) {
                    if ($i > 0) {
                        $ret .= ', ';
                    }
                    $ret .= $this->wrap_value_for_query($nonempty[$i], $this->values[$nonempty[$i]], $conn);
                }
                $ret .= ");\n";
                break;
            case self::SQL_COMMAND_UPDATE:
            case self::SQL_COMMAND_UPDATE_IGNORE:
                $ret = $command . ' `' . $this->get_table_name() . '` SET ';
                for ($i = 0; $i < count($nonempty); $i += 1) {
                    if ($i > 0) {
                        $ret .= ', ';
                    }
                    $ret .= "`{$nonempty[$i]}` = {$this->wrap_value_for_query(
                        $nonempty[$i],
                        $this->values[$nonempty[$i]],
                        $conn
                    )}";
                }
                $ret .= " WHERE `{$this->get_primary_key_name()}` = {$this->wrap_value_for_query(
                    $this->get_primary_key_name(),
                    $this->values[$this->get_primary_key_name()],
                    $conn
                )};\n";
                break;
        }

        Db::close_connection($conn);

        return $ret;
    }
}
