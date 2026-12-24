<?php

declare(strict_types=1);

namespace Drupal\ilas_site_assistant\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\search_api\ServerInterface;
use Psr\Log\LoggerInterface;

/**
 * Turns a PDF into text, page by page.
 *
 * The text comes from the extract handler of the site's Solr server (the
 * same server site search uses; nothing is indexed there). It was measured
 * on 10 December 2026 on all 131 PDFs attached to approved pages, locally
 * and on Pantheon: every file extracts, page boundaries are kept, and on
 * Pantheon an upload of about 1 MB or more fails with "502 Bad Gateway"
 * about one time in three and goes through when repeated. So a failed
 * request is repeated, and this class is only ever called from a Drush
 * command or from cron, never while a visitor or an editor waits.
 */
class PdfTextExtractor {

  /**
   * How often one file is sent before giving up.
   */
  public const ATTEMPTS = 3;

  /**
   * Seconds allowed for one request.
   */
  public const TIMEOUT = 120;

  /**
   * The Search API server whose extract handler is used.
   */
  public const DEFAULT_SERVER = 'pantheon_search';

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected FileSystemInterface $fileSystem,
    protected ConfigFactoryInterface $configFactory,
    protected LoggerInterface $logger,
  ) {}

  /**
   * Extracts the text of a PDF.
   *
   * @param string $uri
   *   The file, for example "public://2025-12/guide.pdf".
   *
   * @return array<int, string>
   *   The pages, keyed by page number from 1. Each is HTML holding only
   *   paragraphs; a page without text is an empty string, so page numbers
   *   stay right.
   *
   * @throws \Drupal\ilas_site_assistant\Service\PdfTextUnavailableException
   *   When the file cannot be read or every attempt failed.
   */
  public function pages(string $uri): array {
    $path = $this->fileSystem->realpath($uri);
    if (!is_string($path) || !is_readable($path)) {
      throw new PdfTextUnavailableException(sprintf('The file %s is not on this server or cannot be read.', $uri));
    }

    $failure = NULL;
    for ($attempt = 1; $attempt <= self::ATTEMPTS; $attempt++) {
      try {
        return self::pagesFromXhtml($this->extractXhtml($path));
      }
      catch (\Throwable $throwable) {
        $failure = $throwable;
        $this->logger->notice('PDF text extraction attempt @attempt of @attempts failed for @uri: @class', [
          '@attempt' => $attempt,
          '@attempts' => self::ATTEMPTS,
          '@uri' => $uri,
          '@class' => get_class($throwable),
        ]);
      }
    }

    throw new PdfTextUnavailableException(sprintf('The text of %s could not be extracted in %d attempts (%s).', $uri, self::ATTEMPTS, $failure === NULL ? 'no reason given' : get_class($failure)), 0, $failure);
  }

  /**
   * Sends one file to the extract handler and returns its XHTML.
   *
   * @param string $path
   *   Absolute path of the file.
   */
  protected function extractXhtml(string $path): string {
    $server_id = (string) ($this->configFactory->get('ilas_site_assistant.settings')->get('pdf_passages.extract_server') ?: self::DEFAULT_SERVER);
    $server = $this->entityTypeManager->getStorage('search_api_server')->load($server_id);
    if (!$server instanceof ServerInterface || !$server->status()) {
      throw new \RuntimeException(sprintf('Search server %s is not available.', $server_id));
    }
    $backend = $server->getBackend();
    if (!method_exists($backend, 'getSolrConnector')) {
      throw new \RuntimeException(sprintf('Search server %s is not a Solr server.', $server_id));
    }

    $connector = $backend->getSolrConnector();
    $query = $connector->getExtractQuery();
    $query->setExtractOnly(TRUE);
    $query->setExtractFormat('xml');
    $query->setFile($path);
    $endpoint = NULL;
    $connector->adjustTimeout(self::TIMEOUT, 'index_timeout', $endpoint);
    $result = $connector->extract($query, $endpoint);

    $xhtml = (string) $connector->getContentFromExtractResult($result, $path);
    if (!str_contains($xhtml, '<div class="page"')) {
      throw new \RuntimeException('The extract handler returned no pages.');
    }

    return $xhtml;
  }

  /**
   * Cuts the extract handler's XHTML into pages.
   *
   * Tika writes one <div class="page"> per page, with the page's text in
   * paragraphs.
   *
   * @return array<int, string>
   *   Page HTML keyed by page number from 1.
   */
  public static function pagesFromXhtml(string $xhtml): array {
    $chunks = preg_split('/<div\s+class="page"\s*>/i', $xhtml) ?: [];
    array_shift($chunks);

    $pages = [];
    foreach ($chunks as $index => $chunk) {
      $html = strip_tags($chunk, '<p>');
      // A paragraph that holds nothing but white space is layout, not text.
      $html = (string) preg_replace('/<p\s*\/>|<p>\s*<\/p>/i', '', $html);
      $pages[$index + 1] = trim($html);
    }

    return $pages;
  }

}
