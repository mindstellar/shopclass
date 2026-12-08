<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * Pins what meta_description() emits for each page shape.
 *
 * The failure this guards is silent and only visible at scale: a listing index
 * whose description leads with the category blurb reads fine on one page and is
 * a duplicate across every city in that category, because the part that differs
 * sits past the truncation point. So the assertions here are mostly about
 * ORDER and about two pages differing, not about exact wording.
 *
 * DB-free.  Usage: php tests/unit/content/meta-description.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

osc_set_preference('pageTitle', 'My Site');
osc_set_preference('pageDesc', 'A classifieds site.');

// The one category of the page, where the real model reads the whole table when it is made.
test_instance(Category::class, new class () extends Category {
    public array $row = array();

    public function __construct()
    {
    }

    public function findByPrimaryKey($categoryID, $locale = '')
    {
        return $this->row;
    }
});

/** Open a page, with what its controller hands the theme. */
function open_page(array $query, array $view = array()): void
{
    test_instance(View::class, null);
    test_visit($query);
    foreach ($view as $name => $value) {
        View::getInstance()->_exportVariableToView($name, $value);
    }
}

/** A listing index, as CWebSearch fills it. */
function search_page(array $over): void
{
    $over += array('pattern' => '', 'category_name' => '', 'category_description' => '', 'city' => '', 'region' => '', 'country' => '', 'total' => 0, 'capped' => false);
    Category::getInstance()->row = array('pk_i_id' => '3', 's_name' => $over['category_name'], 's_description' => $over['category_description']);
    open_page(array('page' => 'search'), array(
        'search_pattern'      => $over['pattern'],
        'search_category'     => $over['category_name'] . $over['category_description'] === '' ? array() : array('3'),
        'search_city'         => $over['city'],
        'search_region'       => $over['region'],
        'search_country'      => $over['country'],
        'search_total_items'  => $over['total'],
        'search_total_capped' => $over['capped'],
    ));
}

$BLURB = 'Business opportunities and franchise - franchise for sale, business partnership, '
    . 'distributorship, dealership and investment opportunities.';

harness_section('listing index: the location survives truncation');

search_page(array('category_name' => 'Business Opportunities',
    'category_description' => $BLURB, 'city' => 'AmbalaCantt', 'total' => 7));
$ambala = meta_description();
search_page(array('category_name' => 'Business Opportunities',
    'category_description' => $BLURB, 'city' => 'Ghaziabad', 'total' => 42));
$ghaziabad = meta_description();

check('city page opens with category and city', strpos($ambala, 'Business Opportunities in AmbalaCantt') === 0, $ambala);
check('two cities in one category differ', $ambala !== $ghaziabad, $ambala);
check('the difference is inside the visible window',
    substr($ambala, 0, 120) !== substr($ghaziabad, 0, 120), substr($ambala, 0, 120));
check('stays inside the budget', mb_strlen($ambala) <= OSC_META_DESCRIPTION_LENGTH, (string)mb_strlen($ambala));
check('a long blurb still gets in', strpos($ambala, 'Business opportunities and franchise') !== false, $ambala);

harness_section('count');

pin('singular', 'Cars in Pune - 1 listing.', (function () {
    search_page(array('category_name' => 'Cars', 'city' => 'Pune', 'total' => 1));
    return meta_description();
})());
pin('plural', 'Cars in Pune - 24 listings.', (function () {
    search_page(array('category_name' => 'Cars', 'city' => 'Pune', 'total' => 24));
    return meta_description();
})());
pin('a capped count reads as more than the cap', 'Cars in Pune - 1,000+ listings.', (function () {
    search_page(array('category_name' => 'Cars', 'city' => 'Pune', 'total' => 1000, 'capped' => true));
    return meta_description();
})());
pin('an empty result set claims no count', 'Cars in Pune.', (function () {
    search_page(array('category_name' => 'Cars', 'city' => 'Pune', 'total' => 0));
    return meta_description();
})());

harness_section('the other listing-index shapes');

pin('city only', 'Classified ads in Patna - 312 listings.', (function () {
    search_page(array('city' => 'Patna', 'total' => 312));
    return meta_description();
})());
pin('region only', 'Classified ads in Assam - 90 listings.', (function () {
    search_page(array('region' => 'Assam', 'total' => 90));
    return meta_description();
})());
pin('city wins over region and country', 'Classified ads in Patna - 5 listings.', (function () {
    search_page(array('city' => 'Patna', 'region' => 'Bihar', 'country' => 'India', 'total' => 5));
    return meta_description();
})());
pin('a typed query describes the page better than its category', 'laptop in Pune - 18 listings.', (function () {
    search_page(array('pattern' => 'laptop', 'category_name' => 'Electronics', 'city' => 'Pune', 'total' => 18));
    return meta_description();
})());
pin('an unfiltered index falls back to the site description', 'A classifieds site.', (function () {
    search_page(array('total' => 900));
    return meta_description();
})());

harness_section('a fragment of a blurb is worse than none');

// A typed query is unbounded, so it is what actually drives the headline past the
// point where a blurb still fits.
$LONG = 'used maruti suzuki swift vdi diesel manual second owner under five lakh with '
    . 'service history and insurance valid';
search_page(array('pattern' => $LONG, 'category_description' => $BLURB,
    'city' => 'Thiruvananthapuram', 'total' => 12));
$tight = meta_description();
check('no room left, so no blurb', strpos($tight, 'Business opportunities') === false, $tight);
check('the headline is intact', strpos($tight, 'Thiruvananthapuram') !== false, $tight);

harness_section('listing page');

pin('leads with the listing\'s own words', 'We provide reliable type approval services in Peru.', (function () {
    open_page(array('page' => 'item', 'id' => '7'), array('item' => array('pk_i_id' => '7', 's_category_name' => 'Other Services', 's_city' => 'Lima',
        'locale' => array('en_US' => array('s_description' => '<p>We provide reliable type approval services in Peru.</p>')))));
    return meta_description();
})());
pin('falls back to category and city when there are no words', 'Other Services Lima', (function () {
    open_page(array('page' => 'item', 'id' => '7'), array('item' => array('pk_i_id' => '7', 's_category_name' => 'Other Services', 's_city' => 'Lima')));
    return meta_description();
})());

harness_section('static page');

pin(
    'a tag is a word boundary, not nothing',
    'What is Shopclass? Shopclass is a classifieds platform.',
    (function () {
        open_page(array('page' => 'page', 'id' => '4'), array('page' => array('pk_i_id' => '4',
            'locale' => array('en_US' => array('s_text' => '<h2>What is Shopclass?</h2><p>Shopclass is a classifieds platform.</p>')))));
        return meta_description();
    })()
);

harness_section('home page');

pin('unchanged', 'A classifieds site.', (function () {
    open_page(array());
    return meta_description();
})());

harness_section('public profile and contact page');

pin('a profile uses what the seller wrote', 'Selling tools since 1998.', (function () {
    open_page(array('page' => 'user', 'action' => 'pub_profile', 'id' => '5'), array('user' => array('pk_i_id' => '5', 's_name' => 'Ana', 'locale' => array('en_US' => array('s_info' => 'Selling tools since 1998.')))));
    return meta_description();
})());
pin('and says whose listings they are when they wrote nothing', 'Listings by Ana on My Site.', (function () {
    open_page(array('page' => 'user', 'action' => 'pub_profile', 'id' => '5'), array('user' => array('pk_i_id' => '5', 's_name' => 'Ana')));
    return meta_description();
})());
pin('the contact page says what it is for', 'Send a message to My Site.', (function () {
    open_page(array('page' => 'contact'));
    return meta_description();
})());

exit(harness_result());

/* file end: ./tests/unit/content/meta-description.php */
