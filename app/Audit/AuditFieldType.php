<?php

namespace App\Audit;

/**
 * How a recorded field's values are kept and shown. The values are stored as the database has them (an enum's
 * value, a member's user id, a date string) and turned into words only when the history is shown, so a renamed
 * category or a member who left reads the way the rest of the app shows them today.
 */
enum AuditFieldType: string
{
    case Text = 'text';
    case Number = 'number';
    /** An amount of money, shown with two decimals ("2500.00"); its currency is a field of its own. */
    case Money = 'money';
    case Boolean = 'boolean';
    /** A date without a time, shown in the reader's date format. */
    case Date = 'date';
    /** A moment, shown in the reader's time zone. */
    case DateTime = 'datetime';
    /** A backed enum with a label() method. */
    case Enum = 'enum';
    /** A user id, shown as the name the company knows the person by (Membership::nameOnRecordsSql()). */
    case Member = 'member';
    /** Another record's id, shown with the name its resolver gives. */
    case Reference = 'reference';
    /** Names stored when the change was made, such as a supplier's categories. */
    case List = 'list';
    /** Personal data or free text: the log records that it changed, never the values. */
    case Private = 'private';
}
