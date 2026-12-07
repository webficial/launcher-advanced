'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
let search;
vm.runInNewContext(fs.readFileSync(__dirname + '/../view/adminhtml/web/js/search.js', 'utf8'), {
    define: (_, factory) => { search = factory(); }
});
const items = search.prepare([
    {id:'1',type:'menu',label:'Products',subtitle:'Catalog',keywords:'sku'},
    {id:'2',type:'config',label:'Products',subtitle:'Configuration',keywords:'catalog'},
    {id:'3',type:'config',label:'Price',subtitle:'Delivery Methods Flat Rate',keywords:'carriers/flatrate/price'},
    {id:'4',type:'menu',label:'Product Attributes',subtitle:'Stores',keywords:''}
]);
const ids = (q, mode='all', limit=20) => Array.from(search.rank(items,q,mode,limit), i => i.id);
assert.deepEqual(ids('products'), ['1','2']);
assert.deepEqual(ids('flat rate price'), ['3']);
assert.deepEqual(ids(' PRODUCTS ', 'config'), ['2']);
assert.deepEqual(ids('sku'), ['1']);
assert.deepEqual(ids('products','all',1), ['1']);
assert.deepEqual(ids(''), []);
assert.deepEqual(ids('not found'), []);
assert.deepEqual(ids('product'), ['4','1','2']);
console.log('PASS: 8 local search ranking, duplicate-label, mode and limit checks');

const groups = {products:['sku','product-name'], customers:['customer-name']};
const remote = [{id:'sku:8',entityId:8,type:'sku',label:'ABC'}, {id:'product-name:8',entityId:8,type:'product-name',label:'ABC Shoes'}, {id:'customer-name:8',entityId:8,type:'customer-name',label:'ABC'}];
assert.deepEqual(Array.from(search.merge([],remote,'ABC',groups,25),i=>i.id), ['sku:8','customer-name:8']);
assert.equal(search.identity(remote[0],groups),search.identity(remote[1],groups));
assert.notEqual(search.identity(remote[0],groups),search.identity(remote[2],groups));
assert.equal(search.merge([],remote,'ABC',groups,1)[0].id,'sku:8');
console.log('PASS: 4 combined relevance and entity deduplication checks');

const priorityItems = search.prepare([
    {id:'cfg',type:'config',label:'Shipping',subtitle:'',keywords:''},
    {id:'menu-weak',type:'menu',label:'Delivery Methods',subtitle:'Shipping',keywords:''},
    {id:'menu-exact',type:'menu',label:'Shipping',subtitle:'',keywords:''}
]);
assert.deepEqual(Array.from(search.rank(priorityItems,'shipping','all',20),i=>i.id), ['menu-exact','menu-weak','cfg']);
assert.deepEqual(Array.from(search.rank(priorityItems,'shipping','all',1),i=>i.id), ['menu-exact']);
assert.deepEqual(Array.from(search.rank(priorityItems,'shipping','config',20),i=>i.id), ['cfg']);
assert.deepEqual(Array.from(search.rank(priorityItems,'shipping','menu',20),i=>i.id), ['menu-exact','menu-weak']);
console.log('PASS: 4 menu priority, relevance, limit and explicit filter checks');
const shippingRemote = [{id:'sku:99',entityId:99,type:'sku',label:'Shipping'}];
const localShipping = search.rank(priorityItems,'shipping','all',20);
assert.deepEqual(Array.from(search.merge(localShipping,shippingRemote,'shipping',groups,25),i=>i.id), ['menu-exact','menu-weak','cfg','sku:99']);
assert.deepEqual(Array.from(search.merge(localShipping,shippingRemote,'shipping',groups,2),i=>i.id), ['menu-exact','menu-weak']);
assert.deepEqual(Array.from(search.merge([],shippingRemote,'shipping',groups,25),i=>i.id), ['sku:99']);
console.log('PASS: 3 asynchronous merge priority and cap checks');

const configPaths = search.prepare([
    {id:'cfg-exact',type:'config',label:'Store Name',keywords:'custom/group/name',
        structurePath:'custom/group/name',configPath:'general/store_information/name'},
    {id:'cfg-longer',type:'config',label:'Another Name',keywords:'general/store_information/name_extra',
        configPath:'general/store_information/name_extra'},
    {id:'menu-match',type:'menu',label:'Menu',keywords:'general/store_information/name'}
]);
const configIds = (query, mode='all') => Array.from(search.rank(configPaths,query,mode,20), i=>i.id);
assert.deepEqual(configIds('general/store_information/name'), ['menu-match','cfg-exact','cfg-longer']);
assert.deepEqual(configIds(' GENERAL/STORE_INFORMATION/NAME ', 'config'), ['cfg-exact','cfg-longer']);
assert.deepEqual(configIds('custom/group/name', 'config'), ['cfg-exact']);
assert.deepEqual(configIds('store_information', 'config'), ['cfg-longer','cfg-exact']);
assert.deepEqual(Array.from(search.merge(search.rank(configPaths,'general/store_information/name','all',20),
    [],'general/store_information/name',{},25), i=>i.id), ['menu-match','cfg-exact','cfg-longer']);
console.log('PASS: 5 config storage/structure path, partial match and ranking checks');
