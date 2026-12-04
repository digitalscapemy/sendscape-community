<?php

namespace Tests\Unit;

use App\Models\Contact;
use App\Support\MergeTags;
use Tests\TestCase;

class MergeTagsTest extends TestCase
{
    protected function contact(array $attrs = []): Contact
    {
        $contact = new Contact(array_merge(['email' => 'ana@dest.com', 'first_name' => 'Ana', 'last_name' => 'Lim'], $attrs));
        if (array_key_exists('properties', $attrs)) {
            $contact->properties = $attrs['properties'];
        }

        return $contact;
    }

    public function test_built_ins_render_and_fallbacks_cover_blanks(): void
    {
        $full = MergeTags::valuesFor($this->contact(), 'https://x/u/t');
        $this->assertSame('Hi Ana Lim / Hi Ana Lim', MergeTags::render('Hi {{first_name}} {{last_name|there}} / Hi {{ first_name }} {{ last_name | there }}', $full, false));
        $this->assertSame('ana@dest.com https://x/u/t', MergeTags::render('{{email}} {{unsubscribe_url}}', $full, false));
        $this->assertSame('', MergeTags::render('{{nickname}}', $full, false), 'unknown tag, no fallback: nothing, never raw braces');
        $this->assertSame('friend', MergeTags::render('{{nickname|friend}}', $full, false));

        $blank = MergeTags::valuesFor($this->contact(['last_name' => '']), 'u');
        $this->assertSame('Hi Ana there', MergeTags::render('Hi {{first_name}} {{last_name|there}}', $blank, false), 'an empty value takes the fallback');
        $this->assertSame('Hello there', MergeTags::render('Hello {{first_name|there}}', MergeTags::valuesFor(null, 'u'), false), 'no contact: fallbacks only');
    }

    public function test_data_is_escaped_in_html_but_templates_and_subjects_are_not(): void
    {
        $values = MergeTags::valuesFor($this->contact(['first_name' => '<b>Ana</b> & co']), 'https://x/u?a=1&b=2');

        $this->assertSame('<p>&lt;b&gt;Ana&lt;/b&gt; &amp; co</p>', MergeTags::render('<p>{{first_name}}</p>', $values, true));
        $this->assertSame('<b>Ana</b> & co', MergeTags::render('{{first_name}}', $values, false), 'the subject is a header, not HTML');
        $this->assertSame('<a href="https://x/u?a=1&amp;b=2">bye</a>', MergeTags::render('<a href="{{unsubscribe_url}}">bye</a>', $values, true));
        $this->assertSame('Dear Friend &amp; Co', MergeTags::render('Dear {{nickname|Friend &amp; Co}}', $values, true), 'fallback text is the author\'s template: verbatim, never re-escaped');
    }

    public function test_custom_properties_render_but_never_shadow_a_built_in(): void
    {
        $values = MergeTags::valuesFor($this->contact(['properties' => ['city' => 'Kuala Lumpur', 'first_name' => 'Spoof', 'Bad Key' => 'x', 'nested' => ['a' => 1]]]), 'u');

        $this->assertSame('Ana in Kuala Lumpur', MergeTags::render('{{first_name}} in {{city}}', $values, false));
        $this->assertArrayNotHasKey('Bad Key', $values);
        $this->assertArrayNotHasKey('nested', $values);
    }

    public function test_control_characters_are_stripped_so_a_csv_cell_cannot_break_a_header(): void
    {
        $values = MergeTags::valuesFor($this->contact(['first_name' => "Ana\r\nBcc: evil@x.com\t"]), 'u');

        $this->assertSame('Ana Bcc: evil@x.com', $values['first_name']);
    }

    public function test_tags_lists_every_distinct_name_in_any_spelling(): void
    {
        $this->assertSame(
            ['first_name', 'city', 'unsubscribe_url'],
            MergeTags::tags('{{first_name}} {{ first_name | there }} {{city|KL}} <a href="{{ unsubscribe_url }}">x</a> {{Not Valid}} {{toolongtoolongtoolongtoolongtoolongtoolongtoo}}'),
        );
        $this->assertSame([], MergeTags::tags('no tags here'));
    }
}
