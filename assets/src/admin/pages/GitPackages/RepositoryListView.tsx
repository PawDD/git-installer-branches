import React from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { useToast } from '../../components/toast/toastContext';
import { Button, Icon, NOTICE_TYPES, Notice, Tooltip } from '../../theme';
import { apiGet, apiPost } from '../../utils/apiFetch';
import cn from '../../utils/classnames';
import { VARS } from '../../utils/constants';
import { IGitPackage, IGitPackages } from '../../utils/types';
import styles from './RepositoryListView.css';
import RepositoryUpdateLog from './log/RepositoryUpdateLog';

const RepositoryListView = ({
  repository,
  setRepositories,
  onDelete,
  className = '',
}: {
  repository: IGitPackage;
  setRepositories: (
    packages: IGitPackages | ((prevState: IGitPackages) => IGitPackages)
  ) => void;
  onDelete: () => void;
  className?: string;
}) => {
  const { addToast } = useToast();
  const [logModal, setLogModal] = React.useState<boolean>(false);
  const [loadingUpdate, setLoadingUpdate] = React.useState<string | null>(null);
  const [loadingHookUpdate, setLoadingHookUpdate] = React.useState<
    Array<string>
  >([]);
  const [profileBranch, setProfileBranch] = React.useState<string>('');
  const [loadingProfile, setLoadingProfile] = React.useState<boolean>(false);
  const availableBranches = Object.keys(repository.branches).filter(
    (branch) =>
      branch !== repository.activeBranch &&
      !(repository.branchProfiles || []).includes(branch)
  );
  const webhookHint = __(
    'Configure this URL in GitHub → Settings → Webhooks for push events. Only a push to the active branch triggers an update from that branch. The site must be accessible from GitHub.',
    'shgi'
  );
  const updateUrl = `${VARS.restPluginBase}git-packages-update/${repository.key}/?key=${repository.deployKey}&ref=webhook-update`;
  const deleteLabel = sprintf(
    __('Delete repository: %s', 'shgi'),
    repository.name
  );
  const copyWebhookLabel = __('Copy webhook link', 'shgi');

  const updateRepo = (branch = '') => {
    setLoadingUpdate(branch || repository.activeBranch);
    apiGet<IGitPackage>(
      `${VARS.restPluginNamespace}/git-packages-update/${repository.key}/?key=${
        repository.deployKey
      }&ref=update-trigger${
        branch ? `&profile=${encodeURIComponent(branch)}` : ''
      }`
    )
      .then((resp) => {
        addToast({
          message: __('Update successful'),
          type: NOTICE_TYPES.SUCCESS,
        });
        setRepositories((packages) =>
          packages.map((p) => (p.key === resp.key ? { ...p, ...resp } : p))
        );
      })
      .catch((e) =>
        addToast({
          message: sprintf(
            __('Update failed: %s', 'shgi'),
            typeof e === 'string' && e.trim()
              ? e
              : __('An unexpected error occurred', 'shgi')
          ),
          type: NOTICE_TYPES.ERROR,
          timeout: 10000,
        })
      )
      .finally(() => setLoadingUpdate(null));
  };

  const saveProfile = (branch: string, action: 'add' | 'remove') => {
    setLoadingProfile(true);
    apiPost<IGitPackages>(
      `${VARS.restPluginNamespace}/git-packages-profiles/${repository.key}/`,
      { branch, action }
    )
      .then((packages) => {
        setRepositories(packages);
        setProfileBranch('');
      })
      .catch(() =>
        addToast({
          message: __('Branch profile could not be saved'),
          type: NOTICE_TYPES.ERROR,
        })
      )
      .finally(() => setLoadingProfile(false));
  };

  const updatePostUpdateHook = (key: string, checked: boolean) => {
    setLoadingHookUpdate((hooks) => [...hooks, key]);
    apiPost<IGitPackage>(
      `${VARS.restPluginNamespace}/hooks/post-update-hook/${repository.key}/`,
      { changedHooks: { [key]: checked } }
    )
      .then((resp) => {
        setRepositories((packages) =>
          packages.map((p) => (p.key === resp.key ? { ...p, ...resp } : p))
        );
      })
      .catch((e) =>
        addToast({
          message: __('Hook save failed'),
          type: NOTICE_TYPES.ERROR,
        })
      )
      .finally(() =>
        setLoadingHookUpdate((hooks) => hooks.filter((hook) => hook !== key))
      );
  };

  return (
    <div className={cn(className, styles.root)}>
      <div className={styles.infos}>
        <div className={styles.repositoryHeader}>
          <div className={styles.repositoryIdentity}>
            <h3 className={styles.name}>
              <Icon icon={repository.provider} className={styles.nameHoster} />
              <span>
                {repository.theme ? __('Theme:', 'shgi') + ' ' : ''}
                {repository.name}
                {repository.saveAsMustUsePlugin ? ' (MU)' : ''}
              </span>
            </h3>
            {repository.version !== null && (
              <p className={styles.version}>
                {sprintf(__('Version: %s', 'shgi'), repository.version)}
                <button
                  type="button"
                  className={styles.logButton}
                  onClick={() => setLogModal(true)}
                >
                  <Icon
                    icon="clipboard-text-clock-outline"
                    className={styles.logButtonIcon}
                  />
                </button>
              </p>
            )}
          </div>
          <button
            type="button"
            className={styles.deleteRepository}
            aria-label={deleteLabel}
            title={deleteLabel}
            onClick={onDelete}
          >
            <svg
              viewBox="0 0 24 24"
              width="18"
              height="18"
              fill="none"
              stroke="currentColor"
              strokeWidth="1.8"
              strokeLinecap="round"
              strokeLinejoin="round"
              aria-hidden="true"
            >
              <path d="M3 6h18M9 6V4h6v2M5 6l1 14h12l1-14M10 10v6M14 10v6" />
            </svg>
          </button>
        </div>
        {repository.version === null ? (
          <Notice className={styles.error} type={NOTICE_TYPES.ERROR}>
            {repository.theme
              ? __('The Theme does not seem to be installed', 'shgi')
              : __('The Plugin does not seem to be installed', 'shgi')}
          </Notice>
        ) : (
          <React.Fragment>
            <RepositoryUpdateLog
              repoKey={repository.key}
              name={repository.name}
              setModal={setLogModal}
              modal={logModal}
            />
            <p className={styles.repo}>
              {repository.baseUrl}{' '}
              <code className={styles.repoBranch}>
                <Icon icon="source-branch" className={styles.repoBranchIcon} />{' '}
                {repository.activeBranch}
              </code>
            </p>
            {repository.dir && (
              <p
                dangerouslySetInnerHTML={{
                  __html: sprintf(
                    __('Directory: %s', 'shgi'),
                    `<code>./${repository.dir}</code>`
                  ),
                }}
              />
            )}
            <p className={styles.webhookUpdate}>
              {repository.provider === 'github' && (
                <React.Fragment>
                  <button
                    type="button"
                    className={styles.webhookInfo}
                    aria-label={__('Webhook help', 'shgi')}
                    aria-describedby={`${repository.key}-webhook-help`}
                  >
                    <span aria-hidden="true">i</span>
                  </button>
                  <span
                    id={`${repository.key}-webhook-help`}
                    className={styles.webhookTooltip}
                    role="tooltip"
                  >
                    {webhookHint}
                  </span>
                </React.Fragment>
              )}
              <label htmlFor={`${repository.key}-webhook-url`}>
                {__('Webhook:', 'shgi')}
              </label>
              <input
                id={`${repository.key}-webhook-url`}
                className={styles.webhookUpdateInput}
                value={updateUrl}
                type="text"
                disabled
              />
              {Boolean(navigator.clipboard) && (
                <button
                  type="button"
                  className={styles.copyButton}
                  onClick={() => {
                    addToast({
                      message: __(
                        'Webhook Update URL was copied to the clipboard',
                        'shgi'
                      ),
                      type: NOTICE_TYPES.SUCCESS,
                    });
                    navigator.clipboard.writeText(updateUrl);
                  }}
                  title={copyWebhookLabel}
                  aria-label={copyWebhookLabel}
                >
                  <Icon icon="copy" aria-hidden="true" />
                </button>
              )}
            </p>
            {Object.keys(VARS.postupdateHooks).length !== 0 && (
              <p className={styles.postupdateHook}>
                <b>{__('Postupdate Hooks', 'shgi')}:</b>
                {Object.entries(VARS.postupdateHooks).map(
                  ([key, { title, description }]) => {
                    const tooltipRef = React.useRef<HTMLSpanElement>(null);
                    return (
                      <React.Fragment key={key}>
                        <Tooltip
                          tooltipRef={tooltipRef}
                          key={key}
                          maxWidth={300}
                        >
                          {description}
                        </Tooltip>
                        <span ref={description ? tooltipRef : null}>
                          <input
                            id={`${repository.key}-update-post-update-hook-${key}`}
                            type="checkbox"
                            onChange={(e) =>
                              updatePostUpdateHook(key, e.target.checked)
                            }
                            defaultChecked={
                              (repository.postupdateHooks || []).indexOf(
                                key
                              ) !== -1
                            }
                            disabled={loadingHookUpdate.indexOf(key) !== -1}
                          />
                          <label
                            htmlFor={`${repository.key}-update-post-update-hook-${key}`}
                          >
                            {' '}
                            {title}
                          </label>
                        </span>
                      </React.Fragment>
                    );
                  }
                )}
              </p>
            )}
            {repository.provider === 'github' && (
              <div className={styles.addProfile}>
                {repository.branchListError && (
                  <Notice type={NOTICE_TYPES.ERROR}>
                    {__(
                      'Could not refresh branches. The previous list is retained. Check repository access and try again.',
                      'shgi'
                    )}
                    <Button onClick={() => window.location.reload()}>
                      {__('Try again', 'shgi')}
                    </Button>
                  </Notice>
                )}
                <label htmlFor={`${repository.key}-profile-branch`}>
                  {__('Select branch', 'shgi')}
                </label>
                <select
                  id={`${repository.key}-profile-branch`}
                  value={profileBranch}
                  disabled={
                    availableBranches.length === 0 ||
                    loadingProfile ||
                    loadingUpdate !== null
                  }
                  onChange={(event) => setProfileBranch(event.target.value)}
                >
                  <option value="">
                    {availableBranches.length === 0
                      ? __('All branches have been added', 'shgi')
                      : __('Select a branch to add', 'shgi')}
                  </option>
                  {availableBranches.map((branch) => (
                    <option key={branch} value={branch}>
                      {branch}
                    </option>
                  ))}
                </select>
                <Button
                  buttonType="primary"
                  loading={loadingProfile}
                  disabled={
                    !availableBranches.includes(profileBranch) ||
                    loadingUpdate !== null
                  }
                  onClick={() => saveProfile(profileBranch, 'add')}
                >
                  {__('Add branch profile', 'shgi')}
                </Button>
              </div>
            )}
          </React.Fragment>
        )}
      </div>
      <div className={styles.controls}>
        {repository.provider === 'github' ? (
          <div className={styles.profiles}>
            <strong className={styles.profileHeading}>
              {__('GitHub branch profiles', 'shgi')}
            </strong>
            {Array.from(
              new Set([
                ...(repository.branchProfiles || []),
                repository.activeBranch,
              ])
            ).map((branch) => {
              const active = branch === repository.activeBranch;
              const status = repository.branchStatuses?.[branch];
              const missing = status === 'missing';
              const blocked = status === 'missing' || status === 'invalid';
              const branchVersion = repository.branchVersions?.[branch];
              const sameVersion =
                active &&
                !!branchVersion &&
                branchVersion === repository.version;
              // Use the same update decision as the menu badge.
              const showUpdate =
                active && repository.updateAvailable && branchVersion;
              const statusHint =
                status === 'missing'
                  ? __('This branch no longer exists.', 'shgi')
                  : status === 'invalid'
                  ? __(
                      'No plugin or theme headers were found in the configured directory.',
                      'shgi'
                    )
                  : status === 'error'
                  ? __(
                      'Could not refresh this branch. The displayed version is the last known version.',
                      'shgi'
                    )
                  : !branchVersion
                  ? __('Version unavailable', 'shgi')
                  : '';
              return (
                <div
                  className={cn(styles.profile, {
                    [styles.profileActive]: active,
                  })}
                  key={branch}
                >
                  <span className={styles.profileName}>
                    <span>{branch}</span>
                    {active && <small>{__('Active', 'shgi')}</small>}
                  </span>
                  {!missing && (
                    <Button
                      buttonType="primary"
                      loading={loadingUpdate === branch}
                      disabled={
                        loadingUpdate !== null ||
                        loadingProfile ||
                        blocked ||
                        sameVersion
                      }
                      title={
                        sameVersion
                          ? __('This version is already installed.', 'shgi')
                          : undefined
                      }
                      onClick={() => updateRepo(branch)}
                    >
                      {active ? __('Update', 'shgi') : __('Switch', 'shgi')}
                    </Button>
                  )}
                  {missing ? (
                    <p className={styles.profileMissing}>
                      <strong>
                        {__('This branch no longer exists.', 'shgi')}
                      </strong>
                      {active && (
                        <span>
                          {__(
                            'The site keeps using the last deployed files. Switch to an existing branch (add its profile if needed) before removing this profile.',
                            'shgi'
                          )}
                        </span>
                      )}
                    </p>
                  ) : (
                    <small className={styles.profileTargetVersion}>
                      {showUpdate
                        ? `${repository.version} → ${branchVersion}`
                        : branchVersion || '—'}
                      {statusHint && (
                        <span
                          className={styles.profileStatus}
                          title={statusHint}
                          aria-label={statusHint}
                          role="img"
                          tabIndex={0}
                        >
                          ⚠
                        </span>
                      )}
                    </small>
                  )}
                  {!active && (
                    <Button
                      className={styles.removeProfile}
                      buttonType="delete"
                      loading={loadingProfile}
                      disabled={loadingUpdate !== null || loadingProfile}
                      title={__(
                        'Removes only this profile. Installed files are kept.',
                        'shgi'
                      )}
                      onClick={() => saveProfile(branch, 'remove')}
                    >
                      {__('Remove profile', 'shgi')}
                    </Button>
                  )}
                </div>
              );
            })}
          </div>
        ) : (
          <Button
            buttonType="primary"
            loading={loadingUpdate !== null}
            onClick={() => updateRepo()}
          >
            {__('Update', 'shgi')}
          </Button>
        )}
      </div>
    </div>
  );
};

export default RepositoryListView;
