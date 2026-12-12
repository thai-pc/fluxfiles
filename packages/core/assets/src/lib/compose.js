// Merge component parts into one object WITHOUT evaluating getters. Object spread
// ({...part}) would call every `get x()` once and freeze the result as a plain value,
// so copy the property descriptors instead. Later parts win on a duplicate name, as
// they did in the single object literal this replaces.
export function compose(target, ...parts) {
    for (const part of parts) {
        Object.defineProperties(target, Object.getOwnPropertyDescriptors(part));
    }
    return target;
}
