export const mfaRequiredSelector = state => !!state?.auth?.mfaRequired;

export const biometryTypeSelector = state => state?.common?.biometryAuthType;

export const currentUserEmailSelector = state =>
  state?.user?.currentUser?.email;
