<?php

namespace Miraheze\RequestCustomDomain;

use MediaWiki\Extension\Notifications\Model\Event;
use MediaWiki\FileRepo\RepoGroup;
use MediaWiki\JobQueue\JobQueueGroupFactory;
use MediaWiki\JobQueue\JobSpecification;
use MediaWiki\Language\MessageLocalizer;
use MediaWiki\Logging\ManualLogEntry;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\User\ActorStoreFactory;
use MediaWiki\User\User;
use MediaWiki\User\UserFactory;
use MediaWiki\User\UserGroupManagerFactory;
use Miraheze\CreateWiki\Redirects\RedirectType;
use Miraheze\CreateWiki\Services\RedirectManager;
use Miraheze\ManageWiki\Helpers\Factories\ModuleFactory;
use Miraheze\RequestCustomDomain\Jobs\RequestCustomDomainCFAddJob;
use StatusValue;
use stdClass;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\IDBAccessObject;
use Wikimedia\Rdbms\Platform\ISQLPlatform;
use Wikimedia\Rdbms\SelectQueryBuilder;

class RequestManager {

	private const IGNORED_USERS = [
		'RequestCustomDomain Extension',
	];

	private IDatabase $dbw;
	private stdClass|false $row;

	private int $ID;

	public function __construct(
		private readonly ActorStoreFactory $actorStoreFactory,
		private readonly IConnectionProvider $connectionProvider,
		private readonly JobQueueGroupFactory $jobQueueGroupFactory,
		private readonly RepoGroup $repoGroup,
		private readonly MessageLocalizer $messageLocalizer,
		private readonly UserFactory $userFactory,
		private readonly UserGroupManagerFactory $userGroupManagerFactory,
		private readonly ?ModuleFactory $moduleFactory,
		private readonly ?RedirectManager $redirectManager,
	) {
	}

	public function loadFromID( int $requestID ): void {
		$this->dbw = $this->connectionProvider->getPrimaryDatabase( 'virtual-requestcustomdomain' );
		$this->ID = $requestID;

		$this->row = $this->dbw->newSelectQueryBuilder()
			->select( ISQLPlatform::ALL_ROWS )
			->from( 'customdomain_requests' )
			->where( [ 'request_id' => $requestID ] )
			->caller( __METHOD__ )
			->fetchRow();
	}

	/**
	 * @return bool
	 */
	public function exists(): bool {
		return (bool)$this->row;
	}

	/**
	 * @param string $comment
	 * @param User $user
	 */
	public function addComment( string $comment, User $user ) {
		$this->dbw->newInsertQueryBuilder()
			->insertInto( 'customdomain_request_comments' )
			->row( [
				'request_id' => $this->ID,
				'request_comment_text' => $comment,
				'request_comment_timestamp' => $this->dbw->timestamp(),
				'request_comment_actor' => $user->getActorId(),
			] )
			->caller( __METHOD__ )
			->execute();

		if (
			ExtensionRegistry::getInstance()->isLoaded( 'Echo' ) &&
			!in_array( $user->getName(), self::IGNORED_USERS )
		) {
			$this->sendNotification( $comment, 'requestcustomdomain-request-comment', $user );
		}
	}

	/**
	 * @param string $comment
	 * @param string $newStatus
	 * @param User $user
	 */
	public function logStatusUpdate( string $comment, string $newStatus, User $user ) {
		$requestQueueLink = SpecialPage::getTitleValueFor( 'RequestCustomDomainQueue', (string)$this->ID );

		$logEntry = new ManualLogEntry( 'requestcustomdomain', 'statusupdate' );
		$logEntry->setPerformer( $user );
		$logEntry->setTarget( $requestQueueLink );

		if ( $comment ) {
			$logEntry->setComment( $comment );
		}

		$logEntry->setParameters(
			[
				'4:request-link:requestID' => $this->ID,
				'5:request-status:requestStatus' => $newStatus,
			]
		);

		$logID = $logEntry->insert( $this->dbw );
		$logEntry->publish( $logID );
	}

	/**
	 * @param string $comment
	 * @param string $type
	 * @param User $user
	 */
	public function sendNotification( string $comment, string $type, User $user ) {
		$requestLink = SpecialPage::getTitleFor( 'RequestCustomDomainQueue', (string)$this->ID )->getFullURL();

		$involvedUsers = array_values( array_filter(
			array_diff( $this->getInvolvedUsers(), [ $user ] )
		) );

		foreach ( $involvedUsers as $receiver ) {
			Event::create( [
				'type' => $type,
				'extra' => [
					'request-id' => $this->ID,
					'request-url' => $requestLink,
					'comment' => $comment,
					'notifyAgent' => true,
				],
				'agent' => $receiver,
			] );
		}
	}

	/**
	 * @return array
	 */
	public function getComments(): array {
		$res = $this->dbw->newSelectQueryBuilder()
			->select( ISQLPlatform::ALL_ROWS )
			->from( 'customdomain_request_comments' )
			->where( [ 'request_id' => $this->ID ] )
			->orderBy( 'request_comment_timestamp', SelectQueryBuilder::SORT_DESC )
			->caller( __METHOD__ )
			->fetchResultSet();

		if ( !$res->numRows() ) {
			return [];
		}

		$comments = [];
		foreach ( $res as $row ) {
			$user = $this->userFactory->newFromActorId( $row->request_comment_actor );

			$comments[] = [
				'comment' => $row->request_comment_text,
				'timestamp' => $row->request_comment_timestamp,
				'user' => $user,
			];
		}

		return $comments;
	}

	/**
	 * @return array
	 */
	public function getInvolvedUsers(): array {
		return array_unique( array_merge( array_column( $this->getComments(), 'user' ), [ $this->getRequester() ] ) );
	}

	/**
	 * @return string[]
	 */
	public function getUserGroupsFromTarget() {
		$userName = $this->getRequester()->getName();
		$remoteUser = $this->actorStoreFactory
			->getUserIdentityLookup( $this->getTarget() )
			->getUserIdentityByName( $userName );

		if ( !$remoteUser ) {
			return [ $this->messageLocalizer->msg( 'requestcustomdomain-usergroups-none' )->text() ];
		}

		return $this->userGroupManagerFactory
			->getUserGroupManager( $this->getTarget() )
			->getUserGroups( $remoteUser );
	}

	/**
	 * @return string
	 */
	public function getReason(): string {
		return $this->row->request_reason;
	}

	/**
	 * @return User
	 */
	public function getRequester(): User {
		return $this->userFactory->newFromActorId( $this->row->request_actor );
	}

	/**
	 * @return string
	 */
	public function getCustomDomain(): string {
		return $this->row->request_customdomain;
	}

	public function getHostname(): string {
		return strtolower( (string)parse_url( $this->getCustomDomain(), PHP_URL_HOST ) );
	}

	public function getType(): RequestType {
		return RequestType::from( $this->row->request_type );
	}

	/**
	 * @return string
	 */
	public function getStatus(): string {
		return $this->row->request_status;
	}

	/**
	 * @return string
	 */
	public function getTarget(): string {
		return $this->row->request_target;
	}

	/**
	 * @return string
	 */
	public function getTimestamp(): string {
		return $this->row->request_timestamp;
	}

	/**
	 * @return bool
	 */
	public function isLocked(): bool {
		return (bool)$this->row->request_locked;
	}

	/**
	 * @param User $user
	 */
	private function logToManageWiki( User $user ) {
		$logEntry = new ManualLogEntry( 'managewiki', 'settings' );
		$logEntry->setPerformer( $user );
		$logEntry->setTarget( SpecialPage::getTitleValueFor( 'RequestCustomDomainQueue', (string)$this->ID ) );
		$logEntry->setComment( "[[Special:RequestCustomDomainQueue/{$this->ID}|Requested]]" );
		$logEntry->setParameters( [ '4::wiki' => $this->getTarget(), '5::changes' => 'servername' ] );
		$logID = $logEntry->insert();
		$logEntry->publish( $logID );
	}

	/**
	 * @param string $fname
	 */
	public function startAtomic( string $fname ) {
		$this->dbw->startAtomic( $fname );
	}

	/**
	 * @param int $locked
	 */
	public function setLocked( int $locked ) {
		$this->dbw->newUpdateQueryBuilder()
			->update( 'customdomain_requests' )
			->set( [ 'request_locked' => $locked ] )
			->where( [ 'request_id' => $this->ID ] )
			->caller( __METHOD__ )
			->execute();
	}

	/**
	 * @param string $reason
	 */
	public function setReason( string $reason ) {
		$this->dbw->newUpdateQueryBuilder()
			->update( 'customdomain_requests' )
			->set( [ 'request_reason' => $reason ] )
			->where( [ 'request_id' => $this->ID ] )
			->caller( __METHOD__ )
			->execute();
	}

	/**
	 * @param string $customDomain
	 */
	public function setCustomDomain( string $customDomain ) {
		$this->dbw->newUpdateQueryBuilder()
			->update( 'customdomain_requests' )
			->set( [ 'request_customdomain' => $customDomain ] )
			->where( [ 'request_id' => $this->ID ] )
			->caller( __METHOD__ )
			->execute();
	}

	/**
	 * @param string $status
	 */
	public function setStatus( string $status ) {
		$this->dbw->newUpdateQueryBuilder()
			->update( 'customdomain_requests' )
			->set( [ 'request_status' => $status ] )
			->where( [ 'request_id' => $this->ID ] )
			->caller( __METHOD__ )
			->execute();

		$this->row->request_status = $status;
	}

	/**
	 * @param string $target
	 */
	public function setTarget( string $target ) {
		$this->dbw->newUpdateQueryBuilder()
			->update( 'customdomain_requests' )
			->set( [ 'request_target' => $target ] )
			->where( [ 'request_id' => $this->ID ] )
			->caller( __METHOD__ )
			->execute();
	}

	public function canRedirect(): bool {
		return $this->redirectManager !== null;
	}

	/**
	 * Does what was requested once the domain is ready to be used.
	 */
	public function apply( User $user ): StatusValue {
		$hostname = $this->getHostname();
		if ( $hostname === '' ) {
			return StatusValue::newFatal( 'requestcustomdomain-customdomain-not-a-url' );
		}

		$reason = "[[Special:RequestCustomDomainQueue/{$this->ID}|Requested]]";
		if ( $this->getType() === RequestType::Redirect ) {
			return $this->redirectManager?->add(
				source: $hostname,
				domain: '',
				target: $this->getTarget(),
				type: RedirectType::Manual,
				expiry: 'infinity',
				performer: $user->getName(),
				reason: $reason
			) ?? StatusValue::newFatal( 'requestcustomdomain-redirects-unavailable' );
		}

		$owner = $this->redirectManager?->getWikiUsingDomain( $hostname );
		if ( $owner !== null && $owner !== $this->getTarget() ) {
			return StatusValue::newFatal( 'requestcustomdomain-domain-in-use', $owner );
		}

		if ( $this->moduleFactory === null ) {
			return StatusValue::newGood();
		}

		if ( $this->redirectManager?->get( $hostname, IDBAccessObject::READ_LATEST ) ) {
			// The wiki would win anyway but this should not come back if it stops using the domain.
			$this->redirectManager->remove( $hostname, $user->getName(), $reason );
		}

		$mwCore = $this->moduleFactory->core( $this->getTarget() );
		$mwCore->setServerName( "https://$hostname" );
		$mwCore->commit();

		$this->logToManageWiki( $user );
		return StatusValue::newGood();
	}

	/**
	 * @param bool $fromForm Whether this is from submitting the request and not from the queue.
	 */
	public function queryCloudflare( bool $fromForm ): void {
		$jobQueueGroup = $this->jobQueueGroupFactory->makeJobQueueGroup();
		$jobQueueGroup->push(
			new JobSpecification(
				RequestCustomDomainCFAddJob::JOB_NAME,
				[
					'id' => $this->ID,
					'fromForm' => $fromForm,
				]
			)
		);
	}

	/**
	 * @param string $fname
	 */
	public function endAtomic( string $fname ) {
		$this->dbw->endAtomic( $fname );
	}
}
