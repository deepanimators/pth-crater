global.__DEV__ = true;
// jest's node env has no FormData (React Native provides one at runtime): minimal recording stand-in.
global.FormData = class FormData {
  constructor() {
    this.fields = [];
  }
  append(k, v) {
    this.fields.push([k, v]);
  }
};
