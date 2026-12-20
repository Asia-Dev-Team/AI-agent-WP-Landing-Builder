<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Types\Composite;

use AsiaDevTeam\LandingBuilder\Components\Types\AbstractComposite;

/**
 * Reviews: quote, author, rating (machine-readable <data value>), date, source, avatar. Source of
 * Review/AggregateRating JSON-LD (roles quote, author, rating, date).
 */
final class ReviewsComposite extends AbstractComposite
{
	public function id(): string
	{
		return 'reviews';
	}

	protected function title(): string
	{
		return 'Reviews';
	}

	protected function description(): string
	{
		return 'Reviews: heading (role title), list (role list) of reviews (role review, li) with a figure (role card): avatar (role avatar), rating (role rating — <data value="N">, named "Rating N of M"), quote (role quote, blockquote), date (role date, time), author (role author, figcaption).';
	}

	public function tags(): array
	{
		return ['section', 'div'];
	}

	public function roles(): array
	{
		return [
			'title' => ['within' => 'root', 'max' => 1, 'types' => ['heading']],
			'list' => ['within' => 'root', 'min' => 1, 'max' => 1],
			'review' => ['within' => 'list', 'min' => 1],
			'quote' => ['within' => 'review', 'min' => 1, 'max' => 1],
			'author' => ['within' => 'review', 'max' => 1],
			'rating' => ['within' => 'review', 'max' => 1],
		];
	}

	public function paramsSchema(): array
	{
		return [
			'type' => 'object',
			'required' => ['items'],
			'additionalProperties' => false,
			'properties' => [
				'title' => self::str(500), 'title_level' => self::level(2),
				'items' => self::list(['type' => 'object', 'required' => ['text', 'author'], 'additionalProperties' => false, 'properties' => [
					'text' => self::str(10000), 'author' => self::str(200), 'rating' => ['type' => 'number', 'minimum' => 0, 'maximum' => 10],
					'max_rating' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10], 'date' => self::str(64, 'ISO 8601 date.'), 'date_text' => self::str(100, 'Visible date.'),
					'source' => self::str(200), 'avatar' => $this->mediaRef(),
				]], 1, 100),
			],
		];
	}

	public function blueprint(array $params, array $env): array
	{
		$reviews = [];
		foreach ((array) ($params['items'] ?? []) as $r) {
			$rating = null;
			if (is_int($r['rating'] ?? null) || is_float($r['rating'] ?? null)) {
				$max = is_int($r['max_rating'] ?? null) ? $r['max_rating'] : 5;
				$v = (float) $r['rating'];
				$stars = str_repeat('★', (int) round(min($v, $max))) . str_repeat('☆', max(0, $max - (int) round(min($v, $max))));
				$value = rtrim(rtrim(number_format($v, 1, '.', ''), '0'), '.');
				$rating = self::n('text', 'rating', ['tag' => 'data', 'content' => ['text' => $stars, 'value' => $value], 'attrs' => ['role' => 'img', 'aria-label' => self::tr($env, 'rating', $value, $max), 'data-max' => (string) $max]]);
			}
			$date = null;
			if (is_string($r['date'] ?? null) && $r['date'] !== '') {
				$date = self::n('text', 'date', ['tag' => 'time', 'content' => ['text' => is_string($r['date_text'] ?? null) ? $r['date_text'] : $r['date'], 'datetime' => $r['date']]]);
			}
			$author = (string) ($r['author'] ?? '') . (is_string($r['source'] ?? null) && $r['source'] !== '' ? ', ' . $r['source'] : '');
			$reviews[] = self::n('group', 'review', ['tag' => 'li'], [self::n('group', 'card', ['tag' => 'figure'], [
				self::image(is_array($r['avatar'] ?? null) ? $r['avatar'] + ['decorative' => true] : null, 'avatar'),
				$rating,
				self::n('quote', 'quote', ['tag' => 'blockquote', 'content' => ['text' => (string) ($r['text'] ?? '')]]),
				$date,
				self::n('text', 'author', ['tag' => 'figcaption', 'content' => ['text' => $author]]),
			])]);
		}
		return ['children' => [
			self::heading($params['title'] ?? null, is_int($params['title_level'] ?? null) ? $params['title_level'] : 2, 'title'),
			self::n('group', 'list', ['tag' => 'ul'], $reviews),
		]];
	}

	public function example(): array
	{
		return ['type' => 'reviews', 'params' => ['title' => 'Reviews', 'items' => [['text' => 'Great bikes, easy pick-up.', 'author' => 'Anna', 'rating' => 5, 'date' => '2026-11-02']]]];
	}
}
