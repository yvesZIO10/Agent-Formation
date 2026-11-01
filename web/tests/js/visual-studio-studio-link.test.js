import {describe,it,expect} from 'vitest';
import {studioResultHref} from '../../resources/assets/js/app/visual-studio/studio-link.js';
const id='019f50ca-1132-7032-af35-6c20b9dbdae8';
describe('les raccourcis Canva vers les Studios',()=>{
 it('ouvrent la ressource dans le bon studio',()=>{
  expect(studioResultHref('image',{id})).toBe('/app/imagine/'+id);
  expect(studioResultHref('video',{id})).toBe('/app/video/'+id);
 });
 it('ne proposent pas de destination pour un média sans identifiant ou audio',()=>{
  expect(studioResultHref('image',{})).toBeNull();
  expect(studioResultHref('audio',{id})).toBeNull();
 });
 it('ne transmettent ni URL arbitraire ni données privées du projet',()=>{
  expect(studioResultHref('image',{id:'../../app/settings'})).toBeNull();
  expect(studioResultHref('image',{id,prompt:'privé',url:'https://provider.invalid/private'})).toBe('/app/imagine/'+id);
 });
});
