<?php

declare(strict_types=1);

namespace App\Models;

/**
 * Stock departments: Men, Women, Boys… A department's listings are at /{slug} on the website (its slug is kept in
 * stock_styles.segment); the men's are on the home page.
 */
final class StockDepartment extends StockSection
{
    /** The department listed on the home page (owner decision 2026-11-09: the stock pages open on the men's jeans). */
    public const HOME = 'men';

    /** The website's own addresses: a department at /{slug} would never be reached. */
    public const RESERVED = [
        'account', 'admin', 'api', 'cart', 'checkout', 'contact', 'forgot-password', 'how-to-order', 'login', 'privacy',
        'reset-password', 'signup', 'terms', 'uploads', 'verify-email',
    ];

    public const SLUG_MAX = 20;

    protected const TABLE = 'stock_departments';

    protected const FILLABLE = ['slug', 'name', 'sort_order'];

    protected const STYLE_COLUMN = 'segment';
}
