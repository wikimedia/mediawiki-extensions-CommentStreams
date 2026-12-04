<?php
/*
 * Permission is hereby granted, free of charge, to any person obtaining a
 * copy of this software and associated documentation files (the "Software"),
 * to deal in the Software without restriction, including without limitation
 * the rights to use, copy, modify, merge, publish, distribute, sublicense,
 * and/or sell copies of the Software, and to permit persons to whom the
 * Software is furnished to do so, subject to the following conditions:
 *
 * The above copyright notice and this permission notice shall be included in
 * all copies or substantial portions of the Software.
 *
 * THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
 * IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
 * FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
 * AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
 * LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING
 * FROM, OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER
 * DEALINGS IN THE SOFTWARE.
 */

namespace MediaWiki\Extension\CommentStreams;

use MediaWiki\Actions\Action;
use MediaWiki\Config\ConfigException;
use MediaWiki\Config\ServiceOptions;
use MediaWiki\Context\IContextSource;
use MediaWiki\Extension\CommentStreams\Store\NamespacePageStore;
use MediaWiki\Html\Html;
use MediaWiki\Output\OutputPage;
use MediaWiki\Page\PageReference;
use MediaWiki\Parser\Parser;
use MediaWiki\Parser\ParserOutput;
use MediaWiki\Parser\PPFrame;
use MediaWiki\Permissions\PermissionManager;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Title\NamespaceInfo;
use MediaWiki\Title\Title;
use MediaWiki\User\TempUser\TempUserConfig;
use MediaWiki\User\User;
use Throwable;

class CommentStreamsHandler {
	public const CONSTRUCTOR_OPTIONS = [
		'CommentStreamsExportCommentsAutomatically'
	];

	public const NAMESPACES_DISABLED = -1;

	public const COMMENTS_ENABLED = 'enabled';
	public const COMMENTS_DISABLED = 'disabled';

	public const COMMENTS_DATA_KEY = 'commentstreams';
	public const COLLAPSE_INITIALLY_DATA_KEY = 'commentstreams-collapse-initially';

	private bool $initialized = false;

	/**
	 * @var bool
	 */
	private $exportCommentsAutomatically;

	/**
	 * @var ICommentStreamsStore
	 */
	private $commentStreamsStore;

	/**
	 * @var NotifierInterface
	 */
	private $notifier;

	/**
	 * @var PermissionManager
	 */
	private $permissionManager;

	/**
	 * @var CommentSerializer
	 */
	private $commentSerializer;

	/**
	 * @var NamespaceInfo
	 */
	private $namespaceInfo;

	/**
	 * @param ServiceOptions $options
	 * @param ICommentStreamsStore $commentStreamsStore
	 * @param NotifierInterface $notifier
	 * @param PermissionManager $permissionManager
	 * @param CommentSerializer $commentSerializer
	 * @param NamespaceInfo $namespaceInfo
	 * @param TempUserConfig $tempUserConfig
	 */
	public function __construct(
		ServiceOptions $options,
		ICommentStreamsStore $commentStreamsStore,
		NotifierInterface $notifier,
		PermissionManager $permissionManager,
		CommentSerializer $commentSerializer,
		NamespaceInfo $namespaceInfo,
		private readonly TempUserConfig $tempUserConfig
	) {
		$options->assertRequiredOptions( self::CONSTRUCTOR_OPTIONS );
		$this->exportCommentsAutomatically = $options->get( 'CommentStreamsExportCommentsAutomatically' );
		$this->commentStreamsStore = $commentStreamsStore;
		$this->notifier = $notifier;
		$this->permissionManager = $permissionManager;
		$this->commentSerializer = $commentSerializer;
		$this->namespaceInfo = $namespaceInfo;
	}

	/**
	 * Implements tag function, <comment-streams/>, which enables
	 * CommentStreams on a page.
	 *
	 * @param ?string $input input between the tags (ignored)
	 * @param array $args tag arguments
	 * @param Parser $parser the parser
	 * @param PPFrame $frame the parent frame
	 * @return string to replace tag with
	 * @noinspection PhpUnusedParameterInspection
	 */
	public function enableCommentStreams(
		?string $input,
		array $args,
		Parser $parser,
		PPFrame $frame
	): string {
		$parser->getOutput()->setExtensionData( self::COMMENTS_DATA_KEY, self::COMMENTS_ENABLED );
		if ( isset( $args['id'] ) ) {
			$ret = '<div class="cs-comments" data-id="' . htmlspecialchars( $args['id'] ) . '"></div>';
		} else {
			$ret = '<div class="cs-comments"></div>';
		}
		return $ret;
	}

	/**
	 * Implements tag function, <no-comment-streams/>, which disables
	 * CommentStreams on a page.
	 *
	 * @param ?string $input input between the tags (ignored)
	 * @param array $args tag arguments
	 * @param Parser $parser the parser
	 * @param PPFrame $frame the parent frame
	 * @return string to replace tag with
	 * @noinspection PhpUnusedParameterInspection
	 */
	public function disableCommentStreams(
		?string $input,
		array $args,
		Parser $parser,
		PPFrame $frame
	): string {
		$parser->getOutput()->setExtensionData( self::COMMENTS_DATA_KEY, self::COMMENTS_DISABLED );
		return '';
	}

	/**
	 * Implements tag function, <comment-streams-initially-collapsed/>, which
	 * makes CommentStreams on a page start as collapsed when the page is viewed.
	 *
	 * @param ?string $input input between the tags (ignored)
	 * @param array $args tag arguments
	 * @param Parser $parser the parser
	 * @param PPFrame $frame the parent frame
	 * @return string to replace tag with
	 * @noinspection PhpUnusedParameterInspection
	 */
	public function initiallyCollapseCommentStreams(
		?string $input,
		array $args,
		Parser $parser,
		PPFrame $frame
	): string {
		$parser->getOutput()->setExtensionData( self::COLLAPSE_INITIALLY_DATA_KEY, true );
		return '';
	}

	/**
	 * initializes the display of comments
	 *
	 * @throws ConfigException
	 */
	public function init( OutputPage $output, ParserOutput $parserOutput ) {
		$showFor = $this->getTitleToShowCommentsFor( $output, $parserOutput );
		if ( $showFor && !$this->initialized ) {
			$this->initialized = true;
			$comments = $this->getComments( $showFor, $output );
			$this->initJS( $output, $parserOutput, $comments, $showFor );
		}
	}

	/**
	 * checks to see if comments should be displayed on this page
	 *
	 * @return Title|null Title object to show comments for, or null if no comments should be shown
	 */
	private function getTitleToShowCommentsFor( OutputPage $output, ParserOutput $parserOutput ): ?Title {
		$commentsEnabled = $parserOutput->getExtensionData( self::COMMENTS_DATA_KEY );
		// don't display comments on this page if they are explicitly disabled
		if ( $commentsEnabled === self::COMMENTS_DISABLED ) {
			return null;
		}

		// don't display comments on any page action other than view action
		if ( Action::getActionName( $output->getContext() ) !== "view" ) {
			return null;
		}

		// if $wgCommentStreamsAllowedNamespaces is not set, display comments
		// in all content namespaces and if set to -1, don't display comments
		// unless they are explicitly enabled on the given page
		$config = $output->getConfig();
		$csAllowedNamespaces = $config->get( 'CommentStreamsAllowedNamespaces' );
		if ( $csAllowedNamespaces === null ) {
			$csAllowedNamespaces = $config->get( 'ContentNamespaces' );
		} elseif (
			$csAllowedNamespaces === self::NAMESPACES_DISABLED && $commentsEnabled !== self::COMMENTS_ENABLED
		) {
			return null;
		} elseif ( !is_array( $csAllowedNamespaces ) ) {
			$csAllowedNamespaces = [ $csAllowedNamespaces ];
		}

		$title = $output->getTitle();
		$namespace = $title->getNamespace();

		// don't display comments in CommentStreams namespace
		if ( $namespace === NS_COMMENTSTREAMS ) {
			return null;
		}

		// don't display comments on pages that do not exist
		if ( !$title->exists() ) {
			return null;
		}

		// don't display comments on redirect pages
		if ( $title->isRedirect() ) {
			return null;
		}

		// display comments on this page if it contains the <comment-streams/> tag function and the
		// user can read the page
		if ( $commentsEnabled === self::COMMENTS_ENABLED &&
			$output->getUser()->probablyCan( 'read', $title ) ) {
			return $title;
		}

		// Set the associated page to the subject page if the title is a talk page and the talk
		// namespace is not specified in $wgCommentStreamsAllowedNamespaces
		if ( $title->isTalkPage() && !in_array( $namespace, $csAllowedNamespaces ) ) {
			// Show subject page comments on talk page if the corresponding subject namespace is allowed
			$namespace = $this->namespaceInfo->getSubject( $namespace );
			$title = Title::makeTitle( $namespace, $title->getDBkey() );
		}
		if ( !$output->getUser()->probablyCan( 'read', $title ) ) {
			// Do not show comments on a page user cannot read
			return null;
		}
		// display comments on this page if this namespace is one of the explicitly allowed namespaces
		if ( in_array( $namespace, $csAllowedNamespaces ) ) {
			return $title;
		}
		return null;
	}

	/**
	 * retrieve all comments for the current page
	 *
	 * @param Title $showFor
	 * @param IContextSource $context
	 * @return Comment[] array of comments
	 */
	private function getComments( Title $showFor, IContextSource $context ): array {
		$commentData = [];

		$comments = $this->commentStreamsStore->getAssociatedComments( $showFor );

		$config = $context->getConfig();
		$newestStreamsOnTop = $config->get( 'CommentStreamsNewestStreamsOnTop' );
		$votingEnabled = $config->get( 'CommentStreamsEnableVoting' );
		$sortedComments = $this->sortComments(
			$comments,
			$newestStreamsOnTop,
			$votingEnabled
		);

		foreach ( $sortedComments as $comment ) {
			$parentJSON = $this->commentSerializer->serializeComment( $comment, $context );
			$replies = $this->commentStreamsStore->getReplies( $comment );

			$sortedReplies = $this->sortReplies( $replies );
			foreach ( $sortedReplies as $reply ) {
				$parentJSON['children'][] = $this->commentSerializer->serializeReply( $reply, $context );
			}
			$commentData[] = $parentJSON;
		}
		return $commentData;
	}

	/**
	 * initialize JavaScript
	 *
	 * @param OutputPage $output the OutputPage object
	 * @param ParserOutput $parserOutput
	 * @param Comment[] $comments array of comments on the current page
	 * @param Title $showFor Title object to show comments for
	 * @throws ConfigException
	 */
	private function initJS( OutputPage $output, ParserOutput $parserOutput, array $comments, Title $showFor ) {
		$config = $output->getConfig();

		if ( $parserOutput->getExtensionData( self::COLLAPSE_INITIALLY_DATA_KEY ) ) {
			$initiallyCollapsed = true;
		} else {
			$initiallyCollapsedNamespaces = $config->get( 'CommentStreamsInitiallyCollapsedNamespaces' );
			$initiallyCollapsed = in_array( $output->getTitle()->getNamespace(), $initiallyCollapsedNamespaces );
		}

		$user = $output->getUser();
		$historyHandler = $this->commentStreamsStore->getHistoryHandler();

		$enableVisualEditor = $config->get( 'CommentStreamsEnableVisualEditor' )
			&& ExtensionRegistry::getInstance()->isLoaded( 'VEForAll' );

		$commentStreamsParams = [
			'canComment' => $this->canComment( $user ),
			'willCreateTempAccount' => $this->tempUserConfig->shouldAutoCreate( $user, 'edit' ),
			'isNamed' => $user->isNamed(),
			'moderatorEdit' => $this->permissionManager->userHasRight( $user, 'cs-moderator-edit' ),
			'moderatorDelete' => $this->permissionManager->userHasRight( $user, 'cs-moderator-delete' ),
			'moderatorFastDelete' => $config->get( 'CommentStreamsModeratorFastDelete' ) ? 1 : 0,
			'showLabels' => $config->get( 'CommentStreamsShowLabels' ) ? 1 : 0,
			'newestStreamsOnTop' => $config->get( 'CommentStreamsNewestStreamsOnTop' ) ? 1 : 0,
			'initiallyCollapsed' => $initiallyCollapsed,
			'enableVoting' => $config->get( 'CommentStreamsEnableVoting' ) ? 1 : 0,
			'enableVisualEditor' => $enableVisualEditor ? 1 : 0,
			'enableWatchlist' => $this->notifier->isLoaded() && $user->isNamed() ? 1 : 0,
			'comments' => $comments,
			'historyHandler' => $historyHandler ? json_encode( $historyHandler ) : null,
			'associatedPage' => $showFor->getPrefixedDBkey(),
			'associatedPageId' => $showFor->getId(),
		];
		$output->addJsConfigVars( 'CommentStreams', $commentStreamsParams );
		$output->addModules( 'ext.CommentStreams' );
		if ( $enableVisualEditor ) {
			$output->addModules( 'ext.veforall.main' );
		}
	}

	/**
	 * @param User $user
	 * @return bool whether the user can post comments
	 */
	private function canComment( User $user ): bool {
		if ( !$this->permissionManager->userHasRight( $user, 'cs-comment' ) ) {
			return false;
		}
		// Core does not save edits by IP address when temporary accounts are enabled
		return $user->isRegistered()
			|| !$this->tempUserConfig->isEnabled()
			|| $this->tempUserConfig->shouldAutoCreate( $user, 'edit' );
	}

	/**
	 * Sort an array of comments by creation date and, if enabled, vote diff
	 * Counterintuitively, returns the oldest disussions/lowest vote disussions first if
	 * $newestOnTop is true, since they will be added from bottom up.
	 *
	 * @param Comment[] $comments an array of all comments on a page
	 * @param bool $newestOnTop true if array should be sorted from newest to oldest
	 * @param bool $enableVoting
	 * @return Comment[] sorted array of comments
	 */
	private function sortComments(
		array $comments,
		bool $newestOnTop,
		bool $enableVoting
	): array {
		usort( $comments, function ( Comment $comment1, Comment $comment2 ) use ( $newestOnTop, $enableVoting ) {
			$date1 = $comment1->getCreated()->timestamp;
			$date2 = $comment2->getCreated()->timestamp;
			if ( $enableVoting ) {
				$upvotes1 = $this->commentStreamsStore->getNumUpVotes( $comment1 );
				$downvotes1 = $this->commentStreamsStore->getNumDownVotes( $comment1 );
				$votediff1 = $upvotes1 - $downvotes1;
				$upvotes2 = $this->commentStreamsStore->getNumUpVotes( $comment2 );
				$downvotes2 = $this->commentStreamsStore->getNumDownVotes( $comment2 );
				$votediff2 = $upvotes2 - $downvotes2;
				if ( $votediff1 === $votediff2 ) {
					if ( $upvotes1 === $upvotes2 ) {
						if ( $newestOnTop ) {
							return $date1 < $date2 ? -1 : 1;
						} else {
							return $date1 > $date2 ? -1 : 1;
						}
					} else {
						return $upvotes1 < $upvotes2 ? -1 : 1;
					}
				} else {
					return $votediff1 < $votediff2 ? -1 : 1;
				}
			} else {
				if ( $newestOnTop ) {
					return $date1 < $date2 ? -1 : 1;
				} else {
					return $date1 > $date2 ? -1 : 1;
				}
			}
		} );
		return $comments;
	}

	/**
	 * sort replies to a comment
	 *
	 * @param Reply[] $replies an array of all replies to a comment
	 * @return Reply[] sorted array of replies
	 */
	private function sortReplies( array $replies ): array {
		usort(
			$replies, static function ( Reply $reply1, Reply $reply2 ) {
				$date1 = $reply1->getCreated()->timestamp;
				$date2 = $reply2->getCreated()->timestamp;
				return $date1 < $date2 ? -1 : 1;
			}
		);
		return $replies;
	}

	/**
	 * Add extra pages to the list of pages to export.
	 *
	 * @param string[] $inputPages List of page titles to export
	 * @return PageReference[] List of extra page titles
	 */
	public function getExtraExportPages( array $inputPages ): array {
		if ( !( $this->commentStreamsStore instanceof NamespacePageStore ) ) {
			return [];
		}
		$extraPages = [];
		if ( $this->exportCommentsAutomatically ) {
			foreach ( $inputPages as $page ) {
				try {
					$title = Title::newFromText( $page );
					if ( $title->exists() ) {
						$comments = $this->commentStreamsStore->getAssociatedComments( $title );
						foreach ( $comments as $comment ) {
							$commentPage = Title::newFromID( $comment->getId() );
							if ( $commentPage ) {
								$extraPages[] = $commentPage;
								$replies = $this->commentStreamsStore->getReplies( $comment );
								foreach ( $replies as $reply ) {
									$replyTitle = Title::newFromID( $reply->getId() );
									if ( $replyTitle ) {
										$extraPages[] = $replyTitle;
									}
								}
							}
						}
					}
				} catch ( Throwable $ex ) {
					// Ignore errorsq
				}
			}
		}
		return $extraPages;
	}

	/**
	 * Show TOC for comment streams.
	 *
	 * @param ?string $input input between the tags (ignored)
	 * @param array $args tag arguments
	 * @param Parser $parser the parser
	 * @param PPFrame $frame the parent frame
	 * @return string to replace tag with
	 */
	public function tocTag(
		?string $input,
		array $args,
		Parser $parser,
		PPFrame $frame
	): string {
		$lang = $parser->getTargetLanguage();
		$title = wfMessage( 'commentstreams-toc' )->inLanguage( $lang )->escaped();

		return '<div role="navigation" aria-labelledby="cs-toc-heading" class="cs-toc">'
			. Html::element( 'input', [
				'type' => 'checkbox',
				'role' => 'button',
				'id' => 'cs-toctogglecheckbox',
				'class' => 'toctogglecheckbox',
				'style' => 'display:none',
			] )
			. Html::openElement( 'div', [
				'class' => 'toctitle',
				'lang' => $lang->getHtmlCode(),
				'dir' => $lang->getDir(),
			] )
			. '<h2 id="cs-toc-heading">' . $title . '</h2>'
			. '<span class="toctogglespan">'
			. Html::label( '', 'cs-toctogglecheckbox', [
				'class' => 'toctogglelabel',
			] )
			. '</span>'
			. '</div>'
			. '<ul id="cs-comment-list"></ul></div>';
	}
}
