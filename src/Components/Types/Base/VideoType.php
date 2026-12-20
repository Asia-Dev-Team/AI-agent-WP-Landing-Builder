<?php

declare(strict_types=1);

namespace AsiaDevTeam\LandingBuilder\Components\Types\Base;

use AsiaDevTeam\LandingBuilder\Components\Html;
use AsiaDevTeam\LandingBuilder\Components\Types\AbstractType;
use AsiaDevTeam\LandingBuilder\Core\Errors;
use AsiaDevTeam\LandingBuilder\Core\Render\Issues;
use AsiaDevTeam\LandingBuilder\Core\Render\RenderContext;

/**
 * Video: a player of an allowed source (YouTube, Vimeo, Rutube, VK Video…) behind a facade
 * (deferred loading) or a self-hosted file of the media library (<video> with captions).
 */
final class VideoType extends AbstractType
{
	public function id(): string
	{
		return 'video';
	}

	protected function title(): string
	{
		return 'Video';
	}

	protected function description(): string
	{
		return 'Video. content.url — page of an allowed source (YouTube, Vimeo, Rutube, VK Video, extra providers); shown as a facade (preview + play button, the player loads on click; without JS — a link to the video) unless props.facade=false. content.media — video file of the media library (<video>), content.tracks — captions (WebVTT files). content.title — required accessible title.';
	}

	public function tags(): array
	{
		return ['div', 'figure'];
	}

	public function childrenRule(?array $node = null): string
	{
		return self::CHILDREN_NONE;
	}

	public function interactive(array $node): bool
	{
		return true;
	}

	public function renderedTag(array $node): string
	{
		return EmbedRender::caption(self::content($node)) !== '' ? 'figure' : 'div';
	}

	public function contentSchema(): array
	{
		return self::obj([
			'url' => self::url('Address of the video on an allowed source.'),
			'media' => $this->mediaRef('Self-hosted video file.'),
			'poster' => $this->mediaRef('Preview image (facade, <video poster>).'),
			'title' => self::text('Title of the video (iframe title, facade label).', 500),
			'caption' => self::text('Visible caption.', 5000),
			'tracks' => ['type' => 'array', 'maxItems' => 20, 'items' => self::obj([
				'media' => $this->mediaRef('WebVTT file.'),
				'kind' => ['enum' => ['captions', 'subtitles', 'descriptions', 'chapters']],
				'srclang' => ['type' => 'string', 'pattern' => '^[A-Za-z]{2,8}(-[A-Za-z0-9]{1,8})*$'],
				'label' => ['type' => 'string', 'maxLength' => 200],
				'default' => ['type' => 'boolean'],
			], ['media'])],
		]);
	}

	public function propsSchema(): array
	{
		return self::obj([
			'facade' => ['type' => 'boolean', 'description' => 'Source video: preview + play button, player on click (default components.video_facade).'],
			'aspect_ratio' => ['enum' => \AsiaDevTeam\LandingBuilder\Components\Embed\EmbedService::ASPECTS],
			'controls' => ['type' => 'boolean', 'description' => 'File video: show controls (default true).'],
			'autoplay' => ['type' => 'boolean', 'description' => 'File video: autoplay (requires muted).'],
			'muted' => ['type' => 'boolean'],
			'loop' => ['type' => 'boolean'],
			'playsinline' => ['type' => 'boolean', 'description' => 'File video (default true).'],
			'preload' => ['enum' => ['none', 'metadata', 'auto'], 'description' => 'File video (default metadata).'],
		]);
	}

	public function behavior(): ?string
	{
		return 'embed';
	}

	public function a11y(): array
	{
		return ['content.title names the player; the facade is a link with an accessible label.', 'File videos accept caption tracks.'];
	}

	public function example(): array
	{
		return ['type' => 'video', 'content' => ['url' => 'https://www.youtube.com/watch?v=aqz-KE-bpKQ', 'title' => 'How to rent a bike']];
	}

	public function check(array $node, string $path, array $doc): array
	{
		$c = self::content($node);
		$out = EmbedRender::checkUrl($this->kit, $c['url'] ?? null, $path . '/content/url', self::nodeId($node), 'video');
		if (!isset($c['url']) && !isset($c['media'])) {
			$out[] = Errors::item('trl_validation_failed', 'Video needs content.url (source) or content.media (file).', $path . '/content', self::nodeId($node), 'required');
		}
		return $out;
	}

	public function inspect(array $node, string $path, RenderContext $ctx): array
	{
		if ((string) (self::content($node)['title'] ?? '') === '') {
			return [Issues::warning('trl_components_missing_title', 'Video has no content.title: the player is announced without a name.', $path . '/content/title', self::nodeId($node))];
		}
		return [];
	}

	public function render(array $node, RenderContext $ctx): string
	{
		$c = self::content($node);
		$p = self::props($node);
		$id = self::nodeId($node);
		$title = is_string($c['title'] ?? null) && $c['title'] !== '' ? $c['title'] : $this->kit->t($ctx, 'video');
		$poster = null;
		if (is_array($c['poster'] ?? null)) {
			$poster = $this->kit->media(['decorative' => true] + $c['poster'], ['class' => 'trl-embed__poster', 'path' => "/tree/nodes/{$id}/content/poster"], $ctx);
		}
		if (is_string($c['url'] ?? null) && $c['url'] !== '') {
			$m = $this->kit->embed->match($c['url']);
			if ($m === null || $m['kind'] !== 'video') {
				$this->kit->issue($ctx, Issues::error('trl_components_embed_not_allowed', 'Video source is not allowed; nothing rendered.', "/tree/nodes/{$id}/content/url", $id));
				return '';
			}
			$facade = ($p['facade'] ?? $this->kit->nodeSetting($node, $ctx, 'components.video_facade', true)) !== false;
			if ($facade) {
				$this->kit->useBehavior($ctx, 'embed');
				$inner = $this->kit->embed->facade($m, $title, $this->kit->t($ctx, 'play_video', $title), $poster ?: null);
			} else {
				$inner = $this->kit->embed->iframe($m, $title);
			}
			return EmbedRender::wrap($this->kit, $node, $ctx, $inner, EmbedRender::aspect($p, $m['aspect']), EmbedRender::caption($c), ['trl-video']);
		}
		$file = is_array($c['media'] ?? null) ? $this->kit->attachment((int) ($c['media']['attachment'] ?? 0), $ctx) : null;
		if ($file === null) {
			$this->kit->issue($ctx, Issues::error('trl_components_media_missing', 'Video file not found; nothing rendered.', "/tree/nodes/{$id}/content/media", $id));
			return '';
		}
		$posterUrl = is_array($c['poster'] ?? null) ? ($this->kit->attachment((int) ($c['poster']['attachment'] ?? 0), $ctx)['url'] ?? null) : null;
		$attrs = [
			'controls' => ($p['controls'] ?? true) !== false,
			'autoplay' => ($p['autoplay'] ?? false) === true,
			'muted' => ($p['muted'] ?? false) === true || ($p['autoplay'] ?? false) === true,
			'loop' => ($p['loop'] ?? false) === true,
			'playsinline' => ($p['playsinline'] ?? true) !== false,
			'preload' => in_array($p['preload'] ?? null, ['none', 'metadata', 'auto'], true) ? $p['preload'] : 'metadata',
			'poster' => $posterUrl,
			'aria-label' => $title,
		];
		$inner = Html::el('source', ['src' => $file['url'], 'type' => $file['mime'] !== '' ? $file['mime'] : null]);
		foreach ((array) ($c['tracks'] ?? []) as $t) {
			$tf = is_array($t) && is_array($t['media'] ?? null) ? $this->kit->attachment((int) ($t['media']['attachment'] ?? 0), $ctx) : null;
			if ($tf !== null) {
				$inner .= Html::el('track', [
					'src' => $tf['url'],
					'kind' => in_array($t['kind'] ?? null, ['captions', 'subtitles', 'descriptions', 'chapters'], true) ? $t['kind'] : 'captions',
					'srclang' => is_string($t['srclang'] ?? null) ? $t['srclang'] : null,
					'label' => is_string($t['label'] ?? null) ? $t['label'] : null,
					'default' => ($t['default'] ?? false) === true,
				]);
			}
		}
		$inner .= '<a href="' . Html::attr($file['url']) . '">' . Html::text($title) . '</a>';
		$video = Html::el('video', $attrs + ['class' => 'trl-video__file'], $inner);
		$this->kit->useFeature($ctx, 'embed');
		$caption = EmbedRender::caption($c);
		return $this->kit->element($node, $ctx, $caption !== '' ? 'figure' : 'div', $video . ($caption !== '' ? '<figcaption>' . $caption . '</figcaption>' : ''), [], ['trl-video']);
	}
}
