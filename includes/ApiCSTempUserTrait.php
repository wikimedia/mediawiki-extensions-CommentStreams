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

use MediaWiki\Api\ApiCreateTempUserTrait;
use MediaWiki\Api\ApiResult;
use MediaWiki\Api\ApiUsageException;
use MediaWiki\Auth\AuthManager;
use MediaWiki\User\TempUser\TempUserCreator;
use MediaWiki\User\User;
use StatusValue;
use Wikimedia\Message\MessageSpecifier;

/**
 * Creates a temporary account for an anonymous user posting a comment or reply,
 * for API modules that extend ApiBase.
 */
trait ApiCSTempUserTrait {
	use ApiCreateTempUserTrait;

	private ?User $savedTempUser = null;

	/**
	 * Get the user to post as. If temporary accounts are enabled and the user is
	 * anonymous, create a temporary account and switch the session to it.
	 *
	 * Call this after all other checks pass, so that a failed request does not
	 * create an account.
	 *
	 * @param TempUserCreator $tempUserCreator
	 * @param AuthManager $authManager
	 * @return User
	 * @throws ApiUsageException
	 */
	protected function getPostingUser( TempUserCreator $tempUserCreator, AuthManager $authManager ): User {
		$user = $this->getUser();
		if ( $user->isRegistered() || !$tempUserCreator->isEnabled() ) {
			return $user;
		}
		if ( !$tempUserCreator->shouldAutoCreate( $user, 'edit' ) ) {
			$this->dieWithError( 'commentstreams-api-error-post-permissions' );
		}
		$status = $tempUserCreator->create( null, $this->getRequest() );
		if ( !$status->isOK() ) {
			$this->dieStatus( $status );
		}
		$authManager->setRequestContextUserFromSessionUser();
		$this->savedTempUser = $status->getUser();
		return $this->savedTempUser;
	}

	/**
	 * If a temporary account was created, add `tempusercreated` and, if a hook
	 * set one, `tempusercreatedredirect` to the result.
	 */
	protected function addTempUserResult(): void {
		if ( !$this->savedTempUser ) {
			return;
		}
		$params = $this->extractRequestParams();
		$this->getResult()->addValue( null, 'tempusercreated', true );
		$redirectUrl = $this->getTempUserRedirectUrl( $params, $this->savedTempUser );
		if ( $redirectUrl !== '' ) {
			$this->getResult()->addValue( null, 'tempusercreatedredirect', $redirectUrl );
		}
	}

	/** @name   Methods required from ApiBase
	 * @{
	 */

	/**
	 * @see IContextSource::getUser
	 * @return User
	 */
	abstract public function getUser();

	/**
	 * @see ApiBase::getResult
	 * @return ApiResult
	 */
	abstract public function getResult();

	/**
	 * @see ApiBase::extractRequestParams
	 * @param array|bool $options
	 * @return array
	 */
	abstract public function extractRequestParams( $options = [] );

	/**
	 * @see ApiBase::dieWithError
	 * @param string|array|MessageSpecifier $msg
	 * @param string|null $code
	 * @param array|null $data
	 * @param int $httpCode
	 * @return never
	 */
	abstract public function dieWithError( $msg, $code = null, $data = null, $httpCode = 0 );

	/**
	 * @see ApiBase::dieStatus
	 * @param StatusValue $status
	 * @return never
	 */
	abstract public function dieStatus( StatusValue $status );

	/** @} */
}
