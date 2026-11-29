<?php
namespace verbb\xero\controllers;

use verbb\xero\Xero;

use Craft;
use craft\elements\User;
use craft\web\Controller;

use yii\web\ForbiddenHttpException;
use yii\web\Response;

use verbb\auth\Auth;
use verbb\auth\helpers\Session;

use Throwable;

class AuthController extends Controller
{
    // Properties
    // =========================================================================

    protected array|int|bool $allowAnonymous = ['callback'];


    // Public Methods
    // =========================================================================

    public function beforeAction($action): bool
    {
        // Don't require CSRF validation for callback requests
        if ($action->id === 'callback') {
            $this->enableCsrfValidation = false;
        }

        return parent::beforeAction($action);
    }

    public function actionConnect(): ?Response
    {
        $this->requirePermission('accessPlugin-commerce-xero');
        $this->requirePostRequest();

        $organisationId = $this->request->getRequiredParam('organisation');

        try {
            if (!($organisation = Xero::$plugin->getOrganisations()->getOrganisationById($organisationId))) {
                return $this->asFailure(Craft::t('commerce-xero', 'Unable to find organisation “{organisation}”.', ['organisation' => $organisationId]));
            }

            // Keep track of which organisation instance is for, so we can fetch it in the callback
            Session::set('organisationId', $organisationId);

            // Keep track of who started the connection, so the callback can check they're still allowed to finish it
            Session::set('commerceXeroUserId', Craft::$app->getUser()->getId());

            return Auth::$plugin->getOAuth()->connect('commerce-xero', $organisation);
        } catch (Throwable $e) {
            Xero::error('Unable to authorize connect “{organisation}”: “{message}” {file}:{line}', [
                'organisation' => $organisationId,
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return $this->asFailure(Craft::t('commerce-xero', 'Unable to authorize connect “{organisation}”.', ['organisation' => $organisationId]));
        }
    }

    public function actionCallback(): ?Response
    {
        // Restore the session data that we saved before authorization redirection from the cache back to session
        Session::restoreSession($this->request->getParam('state'));

        $this->_requireAuthorizedInitiator();

        // Get both the origin (failure) and redirect (success) URLs
        $origin = Session::get('origin');
        $redirect = Session::get('redirect');

        // Get the organisation we're current authorizing
        if (!($organisationId = Session::get('organisationId'))) {
            Session::setError('commerce-xero', Craft::t('commerce-xero', 'Unable to find organisation.'), true);

            return $this->redirect($origin);
        }

        if (!($organisation = Xero::$plugin->getOrganisations()->getOrganisationById($organisationId))) {
            Session::setError('commerce-xero', Craft::t('commerce-xero', 'Unable to find organisation “{organisation}”.', ['organisation' => $organisationId]), true);

            return $this->redirect($origin);
        }

        try {
            // Fetch the access token and create a Token for us to use
            $token = Auth::$plugin->getOAuth()->callback('commerce-xero', $organisation);

            if (!$token) {
                Session::setError('commerce-xero', Craft::t('commerce-xero', 'Unable to fetch token.'), true);

                return $this->redirect($origin);
            }

            // Save the token to the Auth plugin, with a reference to this plugin
            $token->reference = $organisation->id;
            Auth::$plugin->getTokens()->upsertToken($token);
        } catch (Throwable $e) {
            $error = Craft::t('commerce-xero', 'Unable to process callback for Xero: “{message}” {file}:{line}', [
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            Xero::error($error);

            // Show the error detail in the CP
            Craft::$app->getSession()->setFlash('xero:callback-error', $error);

            return $this->redirect($origin);
        }

        Session::setNotice('commerce-xero', Craft::t('commerce-xero', 'Xero connected.'), true);

        return $this->redirect($redirect);
    }

    public function actionDisconnect(): ?Response
    {
        $this->requirePermission('accessPlugin-commerce-xero');
        $this->requirePostRequest();

        $organisationId = $this->request->getRequiredParam('organisation');

        if (!($organisation = Xero::$plugin->getOrganisations()->getOrganisationById($organisationId))) {
            return $this->asFailure(Craft::t('commerce-xero', 'Unable to find organisation “{organisation}”.', ['organisation' => $organisationId]));
        }

        // Disconnect in Xero first
        $organisation->disconnect();

        // Delete all tokens for this client
        Auth::$plugin->getTokens()->deleteTokenByOwnerReference('commerce-xero', $organisation->id);

        return $this->asModelSuccess($organisation, Craft::t('commerce-xero', 'Xero disconnected.'), 'organisation');
    }


    // Private Methods
    // =========================================================================

    private function _requireAuthorizedInitiator(): void
    {
        $userId = Session::get('commerceXeroUserId');

        // Only accept callbacks for a connection started by a user who can still manage Xero
        if (!is_int($userId) && !(is_string($userId) && ctype_digit($userId))) {
            throw new ForbiddenHttpException('The Xero connection is no longer authorized.');
        }

        $user = Craft::$app->getUsers()->getUserById((int)$userId);

        if (
            !$user ||
            $user->getStatus() !== User::STATUS_ACTIVE ||
            $user->locked ||
            $user->passwordResetRequired ||
            !$user->can('accessPlugin-commerce-xero')
        ) {
            throw new ForbiddenHttpException('The Xero connection is no longer authorized.');
        }
    }

}
