import api from './api.js';

/**
 * Les appels du travail d'Agent disent eux-mêmes ce qui ne va pas, en clair
 * (friendlyError). Le toast automatique affichait en plus le code brut du
 * serveur, par exemple « mission_resource_not_found ».
 */
const quiet = (options = {}) => ({ errorHandler: false, ...options });

export default {
    get: (url, params = {}, options = {}) => api.get(url, params, quiet(options)),
    post: (url, body = {}, options = {}) => api.post(url, body, quiet(options)),
};
